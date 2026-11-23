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
 * Pengujian cakupan data Admin Sub Unit untuk karyawan & penugasan (App\Support\SubUnitAccess).
 *
 *   Ani    Gunung Mas (Definitif)
 *   Budi   Malabar
 *   Citra  Gunung Mas (Definitif) + Malabar (Plt)   -> terlihat kedua admin
 *   Dodi   Gunung Mas 2018–2019, lalu Malabar       -> milik Gunung Mas hanya untuk periode lama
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

    public function test_sub_unit_admin_only_lists_employees_with_assignment_in_its_sub_unit(): void
    {
        $this->actingAsAdminOf($this->gunungMas);
        $this->assertSame(['Ani', 'Citra'], $this->employeeNames('/api/v1/employees'));

        // Citra (jabatan aktif di dua sub unit) juga terlihat oleh Admin Malabar.
        $this->actingAsAdminOf($this->malabar);
        $this->assertSame(['Budi', 'Citra', 'Dodi'], $this->employeeNames('/api/v1/employees'));

        // Admin SDM melihat semua.
        Sanctum::actingAs(User::factory()->create());
        $this->assertCount(4, $this->getJson('/api/v1/employees')->json('data'));
    }

    public function test_period_shows_employees_of_the_sub_unit_at_that_time(): void
    {
        $this->actingAsAdminOf($this->gunungMas);

        // Dodi bertugas di Gunung Mas 2018–2019: terlihat untuk periode lama, tidak untuk sekarang.
        $this->assertContains('Dodi', $this->employeeNames('/api/v1/employees?period=2019-06'));
        $this->assertNotContains('Dodi', $this->employeeNames('/api/v1/employees?period=2026-11'));
        $this->getJson("/api/v1/employees/{$this->dodi->id}?period=2019-06")->assertOk();
        $this->getJson("/api/v1/employees/{$this->dodi->id}")->assertForbidden();
    }

    public function test_employee_of_another_sub_unit_is_refused_with_403(): void
    {
        $this->actingAsAdminOf($this->gunungMas);
        $budiAssignment = $this->budi->assignments()->first();

        $this->getJson("/api/v1/employees/{$this->ani->id}")->assertOk();
        foreach ([
            "/api/v1/employees/{$this->budi->id}",
            "/api/v1/employees/{$this->budi->id}/status-history",
            "/api/v1/employees/{$this->budi->id}/files?type=foto",
            "/api/v1/employees/{$this->budi->id}/bank-accounts",
            "/api/v1/employees/{$this->budi->id}/wage-schemes",
            "/api/v1/position-assignments/{$budiAssignment->id}",
            "/api/v1/position-assignments/{$budiAssignment->id}/supervisor-history",
        ] as $url) {
            $this->getJson($url)
                ->assertForbidden()
                ->assertJsonPath('message', 'Anda tidak memiliki akses ke data ini.');
        }
    }

    public function test_assignment_list_and_export_are_filtered(): void
    {
        $this->actingAsAdminOf($this->gunungMas);

        $employeeIds = collect($this->getJson('/api/v1/position-assignments')->assertOk()->json('data'))->pluck('employee.id')->unique()->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$this->ani->id, $this->citra->id], $employeeIds);

        $exported = array_column(app(EmployeeExportService::class)->rows(null), 'C');
        $this->assertCount(2, $exported);
    }

    public function test_sub_unit_admin_cannot_change_important_fields_but_may_resend_them_unchanged(): void
    {
        $this->actingAsAdminOf($this->gunungMas);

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

    private function employeeIn(SubUnit $subUnit, string $name, array $attributes = []): Employee
    {
        $employee = Employee::factory()->active()->create(['name' => $name, ...$attributes]);
        PositionAssignment::factory()->for($employee)->create(['sub_unit_id' => $subUnit->id]);

        return $employee;
    }

    private function actingAsAdminOf(SubUnit $subUnit): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin($subUnit)->create());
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
