<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceDay;
use App\Models\AttendanceImportBatch;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\OvertimeSetting;
use App\Models\PositionAssignment;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengujian absensi & lembur Admin Sub Unit: hanya KARYAWAN YANG DIKELOLA akun, di SEMUA tanggal (karyawan yang dimutasi
 * tetap di daftar, termasuk tanggal setelah pindah sub unit).
 *
 *   Ani   Casual, Gunung Mas
 *   Budi  Casual, Malabar
 *   Dodi  Casual, Gunung Mas s.d. 15 Oktober, Malabar mulai 16 Oktober (mutasi)
 *
 * Admin Gunung Mas mengelola Ani & Dodi. Hari ini 20 Oktober 2026.
 */
class AttendanceSubUnitTest extends TestCase
{
    use AttendanceTestHelpers, RefreshDatabase;

    private SubUnit $gunungMas;

    private SubUnit $malabar;

    private Employee $ani;

    private Employee $budi;

    private Employee $dodi;

    private User $adminSdm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        $this->adminSdm = User::factory()->create(['name' => 'Admin SDM']);
        Sanctum::actingAs($this->adminSdm);

        $this->gunungMas = SubUnit::factory()->create(['name' => 'Gunung Mas']);
        $this->malabar = SubUnit::factory()->create(['name' => 'Malabar']);
        $this->ani = $this->casual('Ani', '7761');
        $this->budi = $this->casual('Budi', '7530');
        $this->dodi = $this->casual('Dodi', '7999');
        $this->assign($this->ani, $this->gunungMas, '2026-01-01');
        $this->assign($this->budi, $this->malabar, '2026-01-01');
        $this->assign($this->dodi, $this->gunungMas, '2026-01-01', '2026-10-15');
        $this->assign($this->dodi, $this->malabar, '2026-10-16');
    }

    public function test_managed_employee_history_is_accessible_on_every_date(): void
    {
        $this->storeCode($this->dodi, '2026-10-05', 'K');
        $this->storeCode($this->dodi, '2026-10-18', 'K');
        $this->storeOvertime($this->dodi, '2026-10-05', '17:00', '18:00');
        $this->storeOvertime($this->dodi, '2026-10-18', '17:00', '18:00');

        $this->actingAsAdminOf($this->gunungMas, $this->ani, $this->dodi);
        $rows = collect($this->getJson('/api/v1/attendance-summaries?period=2026-10&employee_category=casual')->assertOk()->json('data'))->keyBy('name');
        $this->assertEqualsCanonicalizing(['Ani', 'Dodi'], $rows->keys()->all());
        $this->assertSame(2, $rows['Dodi']['codes']['K']);
        $this->assertSame(2, $rows['Dodi']['regular_overtime']['entries']);

        $detail = $this->getJson("/api/v1/employees/{$this->dodi->id}/attendance?period=2026-10")->assertOk();
        $this->assertSame(['K', true], [$detail->json('data.days.17.status_code'), $detail->json('data.days.17.is_accessible')]);
        $detail->assertJsonCount(2, 'data.overtime');
        $this->assertSame(['2026-10-05', '2026-10-18'], array_column($this->getJson('/api/v1/overtime-entries?period=2026-10&type=lembur_reguler&employee_category=casual')->json('data'), 'date'));

        // Tanggal setelah mutasi boleh diubah; karyawan yang tidak dikelola = 403.
        $this->putJson("/api/v1/employees/{$this->dodi->id}/attendance", ['date' => '2026-10-18', 'status_code' => 'S'])
            ->assertOk()
            ->assertJsonPath('data.days.17.updated_by.role', 'Admin Sub Unit')
            ->assertJsonPath('data.days.17.updated_by.sub_unit_name', 'Gunung Mas');
        $this->getJson("/api/v1/employees/{$this->budi->id}/attendance?period=2026-10")->assertForbidden();
        $budiOvertime = $this->storeOvertime($this->budi, '2026-10-06', '17:00', '18:00');
        $this->putJson("/api/v1/overtime-entries/{$budiOvertime->id}", ['date' => '2026-10-06', 'start_time' => '17:00', 'end_time' => '19:00', 'description' => 'x'])->assertForbidden();
        $this->deleteJson("/api/v1/overtime-entries/{$budiOvertime->id}")->assertForbidden();
        $this->postJson('/api/v1/overtime-entries', [
            'period' => '2026-10', 'employee_id' => $this->budi->id, 'overtime_type' => 'reguler', 'date' => '2026-10-19',
            'start_time' => '17:00', 'end_time' => '18:00', 'description' => 'Acara',
        ])->assertForbidden();

        // Admin Malabar yang hanya mengelola Budi tidak melihat Dodi.
        $this->actingAsAdminOf($this->malabar, $this->budi);
        $rows = collect($this->getJson('/api/v1/attendance-summaries?period=2026-10&employee_category=casual')->json('data'))->keyBy('name');
        $this->assertSame(['Budi'], $rows->keys()->all());
    }

    public function test_attendance_upload_only_touches_managed_employees(): void
    {
        // Data unggahan Superadmin sebelumnya.
        $this->storeCode($this->budi, '2026-10-01', 'K');

        $this->actingAsAdminOf($this->gunungMas, $this->ani, $this->dodi);
        $spreadsheet = $this->template('daftar_hadir');
        $this->setCodes($spreadsheet, $this->ani, [1 => 'K']);
        $this->setCodes($spreadsheet, $this->dodi, [1 => 'K', 19 => 'K']);

        $this->import($spreadsheet, 'daftar_hadir')->assertCreated();

        $codes = AttendanceDay::query()->orderBy('date')->get()
            ->map(fn (AttendanceDay $day) => $day->employee->name.' '.$day->date->day.' '.$day->status_code->value)->sort()->values()->all();
        // Budi (tidak dikelola) tidak tersentuh; Dodi 19 Oktober (setelah mutasi) ikut tersimpan.
        $this->assertSame(['Ani 1 K', 'Budi 1 K', 'Dodi 1 K', 'Dodi 19 K'], $codes);
        $this->assertSame($this->gunungMas->id, AttendanceImportBatch::sole()->sub_unit_id);

        // Batch unggahan hanya terlihat oleh sub unit pengunggah.
        $url = '/api/v1/attendance-imports?period=2026-10&employee_category=casual';
        $this->assertNotNull($this->getJson($url)->assertOk()->json('data.sections.0.active_batch'));
        $this->actingAsAdminOf($this->malabar, $this->budi);
        $this->getJson($url)->assertOk()->assertJsonPath('data.sections.0.active_batch', null)->assertJsonCount(0, 'data.sections.0.batches');
    }

    public function test_mixed_overtime_upload_rejects_rows_of_unmanaged_employees_and_saves_the_rest(): void
    {
        $kept = $this->storeOvertime($this->budi, '2026-10-07', '17:00', '18:00');   // unggahan Excel Superadmin

        $this->actingAsAdminOf($this->gunungMas, $this->ani, $this->dodi);
        $spreadsheet = $this->template('lembur_reguler');
        $this->setOvertimeRows($spreadsheet, 'lembur_reguler', [
            ['7761', '05/10/2026', '17:00', '18:00', 'Acara'],      // Ani: disimpan
            ['7530', '06/10/2026', '17:00', '18:00', 'Acara'],      // Budi (tidak dikelola): ditolak per baris
            ['7999', '17/10/2026', '17:00', '18:00', 'Acara'],      // Dodi 17 Okt (sudah di Malabar, tetap dikelola): disimpan
        ]);

        $rows = $this->preview($spreadsheet, 'lembur_reguler')->assertOk()->json('data.rows');
        $this->assertSame(['peringatan', 'salah', 'peringatan'], array_column($rows, 'status'));   // peringatan = tanggal tanpa kode daftar hadir
        $this->assertSame(['No. Registrasi' => 'Karyawan tidak termasuk karyawan yang Anda kelola'], $this->messages($rows[1]));
        $this->assertTrue($rows[1]['outside_sub_unit']);
        $this->assertFalse($rows[2]['outside_sub_unit']);

        $this->import($spreadsheet, 'lembur_reguler')->assertCreated()->assertJsonPath('data.summary.created', 2);

        $saved = OvertimeEntry::query()->orderBy('date')->get()->map(fn (OvertimeEntry $entry) => $entry->employee->name.' '.$entry->date->day)->all();
        $this->assertSame(['Ani 5', 'Budi 7', 'Dodi 17'], $saved);
        $this->assertTrue(OvertimeEntry::whereKey($kept->id)->exists());   // lembur karyawan yang tidak dikelola tidak ikut diganti
    }

    public function test_dw_recommendation_of_managed_employee_who_moved_mid_period_is_allowed(): void
    {
        OvertimeSetting::current()->update(['dw_default_description' => 'Membantu operasional wisata']);
        $this->actingAsAdminOf($this->gunungMas, $this->dodi);

        $this->postJson('/api/v1/overtime-dw/recommendations', ['period' => '2026-10', 'employees' => [['employee_id' => $this->dodi->id, 'entries' => []]]])
            ->assertSuccessful();
        $this->postJson('/api/v1/overtime-dw/recommendations', ['period' => '2026-10', 'employees' => [['employee_id' => $this->budi->id, 'entries' => []]]])
            ->assertUnprocessable();
    }

    private function assign(Employee $employee, SubUnit $subUnit, string $start, ?string $end = null): void
    {
        PositionAssignment::factory()->for($employee)->create(['sub_unit_id' => $subUnit->id, 'start_date' => $start, 'end_date' => $end]);
    }

    private function actingAsAdminOf(SubUnit $subUnit, Employee ...$managed): void
    {
        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($subUnit)->create(), ...$managed));
    }
}
