<?php

namespace Tests\Feature\Auth;

use App\Models\Employee;
use App\Models\PositionAssignment;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\Employee\EmployeeExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengujian cakupan data Admin Sub Unit untuk karyawan & penugasan (App\Support\SubUnitAccess):
 * hanya KARYAWAN YANG DIKELOLA akun itu, di semua tanggal, walaupun karyawannya di sub unit lain.
 *
 *   Ani    Gunung Mas (Definitif)
 *   Budi   Malabar
 *   Citra  Gunung Mas (Definitif) + Malabar (Plt)
 *   Dodi   Gunung Mas 2018–2019, lalu Malabar
 *
 * Hari ini 17 November 2026.
 */
class SubUnitScopeTest extends TestCase
{
    use RefreshDatabase;

    private SubUnit $gunungMas;

    private SubUnit $malabar;

    private Employee $ani;

    private Employee $budi;

    private Employee $citra;

    private Employee $dodi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-17 10:00:00');

        $this->gunungMas = SubUnit::factory()->create(['name' => 'Gunung Mas']);
        $this->malabar = SubUnit::factory()->create(['name' => 'Malabar']);

        $this->ani = $this->employeeIn($this->gunungMas, 'Ani', [
            'nik' => '20230001', 'registration_number' => '7001', 'employment_status' => 'Karyawan Tetap', 'hire_date' => '2015-01-02',
        ]);
        $this->budi = $this->employeeIn($this->malabar, 'Budi');
        $this->citra = $this->employeeIn($this->gunungMas, 'Citra');
        PositionAssignment::factory()->for($this->citra)->create(['sub_unit_id' => $this->malabar->id, 'assignment_status' => 'Plt']);
        $this->dodi = $this->employeeIn($this->malabar, 'Dodi');
        PositionAssignment::factory()->for($this->dodi)->finished()->create(['sub_unit_id' => $this->gunungMas->id]);
    }

    public function test_sub_unit_admin_only_lists_managed_employees(): void
    {
        // Budi di sub unit lain tetap terlihat karena dikelola; Citra (Gunung Mas) tidak karena tidak dikelola.
        $this->actingAsAdminOf($this->gunungMas, $this->ani, $this->budi);
        $this->assertSame(['Ani', 'Budi'], $this->employeeNames('/api/v1/employees'));

        // Tanpa daftar = tidak melihat siapa pun.
        $this->actingAsAdminOf($this->gunungMas);
        $this->assertSame([], $this->employeeNames('/api/v1/employees'));

        // Superadmin melihat semua.
        Sanctum::actingAs(User::factory()->create());
        $this->assertCount(4, $this->getJson('/api/v1/employees')->json('data'));
    }

    public function test_managed_employee_is_visible_in_every_period(): void
    {
        $this->actingAsAdminOf($this->gunungMas, $this->dodi);

        // Dodi dimutasi ke Malabar tetap terlihat di periode lama maupun sekarang.
        $this->assertSame(['Dodi'], $this->employeeNames('/api/v1/employees?period=2019-06'));
        $this->assertSame(['Dodi'], $this->employeeNames('/api/v1/employees?period=2026-11'));
        $this->getJson("/api/v1/employees/{$this->dodi->id}")->assertOk();
        $this->getJson("/api/v1/employees/{$this->ani->id}?period=2019-06")->assertForbidden();
    }

    public function test_employee_outside_the_managed_list_is_refused_with_403(): void
    {
        $this->actingAsAdminOf($this->gunungMas, $this->ani);
        $budiAssignment = $this->budi->assignments()->first();

        $this->getJson("/api/v1/employees/{$this->ani->id}")->assertOk();
        foreach ([
            "/api/v1/employees/{$this->budi->id}",
            "/api/v1/employees/{$this->budi->id}/status-history",
            "/api/v1/employees/{$this->budi->id}/files?type=foto",
            "/api/v1/employees/{$this->budi->id}/bank-accounts",
            "/api/v1/employees/{$this->budi->id}/wage-schemes",
            "/api/v1/employee-positions/{$budiAssignment->id}",
            "/api/v1/employee-positions/{$budiAssignment->id}/supervisor-history",
        ] as $url) {
            $this->getJson($url)
                ->assertForbidden()
                ->assertJsonPath('message', 'Anda tidak memiliki akses ke data ini.');
        }
    }

    public function test_assignment_list_and_export_are_filtered(): void
    {
        $this->actingAsAdminOf($this->gunungMas, $this->ani, $this->citra);

        $employeeIds = collect($this->getJson('/api/v1/employee-positions')->assertOk()->json('data'))->pluck('employee.id')->unique()->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$this->ani->id, $this->citra->id], $employeeIds);

        $exported = array_column(app(EmployeeExportService::class)->rows(null), 'C');
        $this->assertCount(2, $exported);
    }

    public function test_sub_unit_admin_cannot_change_important_fields_but_may_resend_them_unchanged(): void
    {
        $this->actingAsAdminOf($this->gunungMas, $this->ani);

        // Isian data penting sama dengan yang tersimpan: boleh (front end mengirim seluruh form).
        $this->put("/api/v1/employees/{$this->ani->id}", $this->form(['address' => 'Jl. Puncak']), ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertSame('Jl. Puncak', $this->ani->refresh()->address);

        $this->put("/api/v1/employees/{$this->ani->id}", $this->form([
            'nik' => '20239999', 'registration_number' => '7999', 'employment_status' => 'Karyawan PKWT', 'hire_date' => '2016-01-02',
        ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.nik.0', 'Hanya Superadmin yang dapat mengubah NIK')
            ->assertJsonPath('errors.registration_number.0', 'Hanya Superadmin yang dapat mengubah No. Registrasi')
            ->assertJsonPath('errors.employment_status.0', 'Hanya Superadmin yang dapat mengubah Status Karyawan')
            ->assertJsonPath('errors.hire_date.0', 'Hanya Superadmin yang dapat mengubah Tanggal Masuk');
        $this->assertSame('20230001', $this->ani->refresh()->nik);

        // Admin SDM boleh.
        Sanctum::actingAs(User::factory()->create());
        $this->put("/api/v1/employees/{$this->ani->id}", $this->form(['nik' => '20239999']), ['Accept' => 'application/json'])
            ->assertOk();
    }

    public function test_sub_unit_admin_may_leave_out_locked_important_fields(): void
    {
        $this->actingAsAdminOf($this->gunungMas, $this->ani);
        $form = array_diff_key($this->form(['address' => 'Jl. Kebun']), array_flip(['nik', 'registration_number', 'employment_status', 'hire_date']));

        // Form tanpa data penting (terkunci di front end): tetap tersimpan, data penting tidak berubah.
        $this->put("/api/v1/employees/{$this->ani->id}", $form, ['Accept' => 'application/json'])->assertOk();

        $ani = $this->ani->refresh();
        $this->assertSame('Jl. Kebun', $ani->address);
        $this->assertSame(['20230001', '7001', 'Karyawan Tetap', '2015-01-02'], [$ani->nik, $ani->registration_number, $ani->employment_status, $ani->hire_date->toDateString()]);

        // Tanggal Masuk tersimpan tetap diperiksa terhadap Tanggal Lahir.
        $this->put("/api/v1/employees/{$this->ani->id}", [...$form, 'birth_date' => '2016-01-01'], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.hire_date.0', 'Tanggal Masuk harus setelah Tanggal Lahir');
    }

    private function employeeIn(SubUnit $subUnit, string $name, array $attributes = []): Employee
    {
        $employee = Employee::factory()->active()->create(['name' => $name, ...$attributes]);
        PositionAssignment::factory()->for($employee)->create(['sub_unit_id' => $subUnit->id]);

        return $employee;
    }

    private function actingAsAdminOf(SubUnit $subUnit, Employee ...$managed): void
    {
        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($subUnit)->create(), ...$managed));
    }

    /** @return list<string> nama karyawan di daftar, urut abjad */
    private function employeeNames(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
    }

    /** Isian form lengkap Ani (sama dengan yang tersimpan), bentuknya sama dengan toFormData() di front end. */
    private function form(array $override = []): array
    {
        return array_merge([
            'employment_status' => 'Karyawan Tetap',
            'nik' => '20230001',
            'registration_number' => '7001',
            'name' => 'Ani',
            'ktp_number' => '3201010101010001',
            'gender' => 'Perempuan',
            'birth_place' => 'Bogor',
            'birth_date' => '1990-05-01',
            'hire_date' => '2015-01-02',
            'religion' => 'Islam',
            'marital_status' => 'Kawin',
            'phone' => '081234567890',
            'whatsapp' => '',
            'email' => '',
            'address' => '',
            'save_mode' => 'full',
            'educations' => json_encode([['id' => 'baru-1', 'level' => 'SMA/SMK', 'graduation_year' => '2008', 'keep_certificate_file' => false]]),
            'family_members' => '[]',
        ], $override);
    }
}
