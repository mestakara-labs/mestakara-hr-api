<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditEntity;
use App\Enums\EmployeeActiveStatus;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PositionAssignment;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengujian karyawan yang dikelola akun Admin Sub Unit (/admin-accounts/employee-options, /admin-accounts/{id}/managed-employees).
 */
class ManagedEmployeeTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    private SubUnit $gunungMas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superadmin = User::factory()->create(['name' => 'Superadmin Utama']);
        $this->gunungMas = SubUnit::factory()->create(['name' => 'Agrowisata Gunung Mas']);
        Sanctum::actingAs($this->superadmin);
    }

    /** Karyawan aktif yang menjabat di sub unit tersebut (bawaan: Gunung Mas). */
    private function activeEmployeeIn(?SubUnit $subUnit = null, int $brmLevel = 4): Employee
    {
        $assignment = PositionAssignment::factory()->atBrmLevel($brmLevel)->create(['sub_unit_id' => ($subUnit ?? $this->gunungMas)->id]);
        $assignment->employee->update(['active_status' => EmployeeActiveStatus::Active->value]);

        return $assignment->employee;
    }

    public function test_employee_options_list_active_employees_with_account_info(): void
    {
        $withMobile = $this->activeEmployeeIn(brmLevel: 3);
        $mobileAccount = User::factory()->create(['employee_id' => $withMobile->id, 'role' => null, 'email' => 'ani@kebun.test']);
        $withRole = $this->activeEmployeeIn();
        $roleAccount = User::factory()->subUnitAdmin($this->gunungMas)->create(['employee_id' => $withRole->id]);
        $withoutAccount = $this->activeEmployeeIn();
        Employee::factory()->create(['active_status' => EmployeeActiveStatus::Inactive->value]);

        $items = collect($this->getJson('/api/v1/admin-accounts/employee-options')->assertOk()->json('data.items'))->keyBy('employee.id');

        $this->assertCount(3, $items);
        $this->assertSame('BRM 3', $items[$withMobile->id]['brm_level']);
        $this->assertSame($mobileAccount->email, $items[$withMobile->id]['email']);
        $this->assertTrue($items[$withMobile->id]['has_mobile_account']);
        $this->assertNull($items[$withMobile->id]['admin_account_id']);
        $this->assertSame($roleAccount->id, $items[$withRole->id]['admin_account_id']);
        $this->assertFalse($items[$withoutAccount->id]['has_mobile_account']);
        $this->assertSame('Agrowisata Gunung Mas', $items[$withoutAccount->id]['employee']['sub_unit']['name']);
    }

    public function test_replace_managed_employees_and_summary_counts_sub_units(): void
    {
        $account = User::factory()->subUnitAdmin($this->gunungMas)->create();
        $local = $this->activeEmployeeIn();
        $alsoLocal = $this->activeEmployeeIn();
        $elsewhere = $this->activeEmployeeIn(SubUnit::factory()->create());

        $this->putJson("/api/v1/admin-accounts/{$account->id}/managed-employees", ['employee_ids' => [$local->id, $alsoLocal->id, $elsewhere->id]])
            ->assertOk()
            ->assertJsonPath('data.managed_employees', ['total' => 3, 'in_sub_unit' => 2, 'other_sub_units' => 1]);

        $this->putJson("/api/v1/admin-accounts/{$account->id}/managed-employees", ['employee_ids' => [$local->id]])->assertOk();

        $this->assertSame([$local->id], $this->getJson("/api/v1/admin-accounts/{$account->id}/managed-employees")->assertOk()->json('data.employee_ids'));
        $this->getJson("/api/v1/admin-accounts/{$account->id}")
            ->assertJsonPath('data.managed_employees', ['total' => 1, 'in_sub_unit' => 1, 'other_sub_units' => 0]);
        $this->getJson("/api/v1/admin-accounts/{$this->superadmin->id}")->assertJsonPath('data.managed_employees', null);

        $log = AuditLog::query()->where('entity_type', AuditEntity::User)->where('entity_id', $account->id)->latest('created_at')->first();
        $this->assertNotNull($log);
    }

    public function test_managed_employees_must_be_at_least_one_active_employee(): void
    {
        $account = User::factory()->subUnitAdmin($this->gunungMas)->create();
        $inactive = Employee::factory()->create(['active_status' => EmployeeActiveStatus::Inactive->value]);

        $this->putJson("/api/v1/admin-accounts/{$account->id}/managed-employees", ['employee_ids' => []])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_ids.0', 'Pilih minimal satu karyawan yang dikelola.');
        $this->putJson("/api/v1/admin-accounts/{$account->id}/managed-employees", ['employee_ids' => [$inactive->id]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_ids.0', 'Hanya karyawan aktif yang bisa dikelola.');
    }

    public function test_superadmin_has_no_managed_list(): void
    {
        $this->getJson("/api/v1/admin-accounts/{$this->superadmin->id}/managed-employees")
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_ids.0', 'Superadmin mengelola semua karyawan.');
        $this->putJson("/api/v1/admin-accounts/{$this->superadmin->id}/managed-employees", ['employee_ids' => [$this->activeEmployeeIn()->id]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_ids.0', 'Superadmin mengelola semua karyawan.');
    }

    public function test_only_superadmin_manages_the_list(): void
    {
        $account = User::factory()->subUnitAdmin($this->gunungMas)->create();
        Sanctum::actingAs($account);

        $this->getJson('/api/v1/admin-accounts/employee-options')->assertForbidden();
        $this->getJson("/api/v1/admin-accounts/{$account->id}/managed-employees")->assertForbidden();
    }
}
