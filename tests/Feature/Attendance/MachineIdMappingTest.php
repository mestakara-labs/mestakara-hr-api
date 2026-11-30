<?php

namespace Tests\Feature\Attendance;

use App\Enums\AuditEntity;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\MachineIdMapping;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pemetaan ID mesin finger print: simpan hasil konfirmasi (bulk), pasangan menang atas No. Registrasi, ubah /
 * abaikan / lepas, riwayat, daftar manual + otomatis, pilihan karyawan, Log Audit, dan cakupan Admin Sub Unit.
 */
class MachineIdMappingTest extends TestCase
{
    use AttendanceTestHelpers, FingerprintTestHelpers, RefreshDatabase;

    private Employee $ani;

    private Employee $budi;

    private string $conversionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        Storage::fake(config('hr.file_disk'));
        Sanctum::actingAs(User::factory()->create(['name' => 'Admin SDM']));
        $this->ani = $this->casual('ANI SURYANI', '1218');
        $this->budi = $this->casual('BUDI SANTOSO', '7530');
        $this->conversionId = $this->uploadFingerprint([
            ['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => ['2026-10-01' => ['07:00']]],
            ['machine_id' => '42', 'machine_name' => 'BUDI SANTOSO', 'scans' => ['2026-10-01' => ['07:00']]],
            ['machine_id' => '99', 'machine_name' => 'UJI MESIN', 'scans' => ['2026-10-01' => ['07:00']]],
        ])->json('data.id');
    }

    public function test_bulk_saves_confirmed_pairs_and_matching_uses_them(): void
    {
        $this->postJson('/api/v1/machine-id-mappings/bulk', ['conversion_id' => $this->conversionId, 'items' => [
            ['machine_id' => '42', 'machine_name' => 'BUDI SANTOSO', 'employee_id' => $this->budi->id, 'match_method' => 'manual_picked'],
            ['machine_id' => '99', 'machine_name' => 'UJI MESIN', 'employee_id' => null, 'match_method' => 'ignored'],
        ]])->assertOk()
            ->assertJsonPath('data.0.machine_id', '42')
            ->assertJsonPath('data.0.employee.id', $this->budi->id)
            ->assertJsonPath('data.0.match_method', 'manual_picked')
            ->assertJsonPath('data.0.created_by.name', 'Admin SDM')
            ->assertJsonPath('data.0.origin_conversion.id', $this->conversionId)
            ->assertJsonPath('data.1.employee', null);

        $results = collect($this->getJson("/api/v1/fingerprint-conversions/{$this->conversionId}/matches")->json('data.rows'))->pluck('result', 'machine_id');
        $this->assertSame(['1218' => 'auto_registration', '42' => 'saved_mapping', '99' => 'ignored'], $results->all());
        $this->assertSame(2, AuditLog::query()->where('entity_type', AuditEntity::MachineIdMapping)->count());
    }

    public function test_saved_pair_wins_over_registration_number(): void
    {
        MachineIdMapping::factory()->create(['machine_id' => '1218', 'employee_id' => $this->budi->id]);

        $row = collect($this->getJson("/api/v1/fingerprint-conversions/{$this->conversionId}/matches")->json('data.rows'))->firstWhere('machine_id', '1218');

        $this->assertSame(['saved_mapping', $this->budi->id], [$row['result'], $row['employee']['id']]);
    }

    public function test_bulk_validates_machine_ids_and_employee_choice(): void
    {
        $this->postJson('/api/v1/machine-id-mappings/bulk', ['conversion_id' => $this->conversionId, 'items' => [
            ['machine_id' => '404', 'employee_id' => $this->budi->id, 'match_method' => 'manual_picked'],
        ]])->assertUnprocessable()->assertJsonPath('errors', ['items.0.machine_id' => ['ID mesin 404 tidak ada di file konversi ini']]);

        $this->postJson('/api/v1/machine-id-mappings/bulk', ['conversion_id' => $this->conversionId, 'items' => [
            ['machine_id' => '42', 'employee_id' => null, 'match_method' => 'manual_picked'],
        ]])->assertUnprocessable()->assertJsonPath('errors', ['items.0.employee_id' => ['Karyawan wajib dipilih kecuali ID diabaikan']]);
    }

    public function test_update_ignore_and_release_are_recorded_in_history(): void
    {
        $mapping = MachineIdMapping::factory()->create(['machine_id' => '42', 'employee_id' => $this->budi->id]);

        $this->putJson("/api/v1/machine-id-mappings/{$mapping->id}", ['employee_id' => $this->ani->id, 'match_method' => 'manual_picked'])
            ->assertOk()->assertJsonPath('data.employee.id', $this->ani->id);
        $this->putJson("/api/v1/machine-id-mappings/{$mapping->id}", ['employee_id' => null, 'match_method' => 'ignored'])
            ->assertOk()->assertJsonPath('data.employee', null);

        $history = $this->getJson("/api/v1/machine-id-mappings/{$mapping->id}/history")->assertOk();
        $history->assertJsonPath('data.mapping.machine_id', '42')
            ->assertJsonPath('data.used_count', 0)
            ->assertJsonPath('data.entries.0.action', 'ignored')
            ->assertJsonPath('data.entries.0.description', 'ID diabaikan')
            ->assertJsonPath('data.entries.1.action', 'changed')
            ->assertJsonPath('data.entries.1.description', 'Diubah dari BUDI SANTOSO (7530) ke ANI SURYANI (1218)')
            ->assertJsonPath('data.entries.1.actor.name', 'Admin SDM');

        $this->deleteJson("/api/v1/machine-id-mappings/{$mapping->id}")->assertOk();
        $this->assertNull(MachineIdMapping::find($mapping->id));
        $this->assertDatabaseHas('machine_id_mapping_histories', ['machine_id' => '42', 'action' => 'released']);
    }

    public function test_list_shows_saved_and_automatic_pairs(): void
    {
        MachineIdMapping::factory()->create(['machine_id' => '42', 'employee_id' => $this->budi->id]);

        $response = $this->getJson('/api/v1/machine-id-mappings')->assertOk();

        $response->assertJsonPath('data.counts', ['manual' => 1, 'auto' => 1, 'all' => 2])
            // Urut ID mesin sebagai angka: 42 sebelum 1218.
            ->assertJsonPath('data.items.0.machine_id', '42')
            ->assertJsonPath('data.items.1.machine_id', '1218')
            ->assertJsonPath('data.items.1.id', null)
            ->assertJsonPath('data.items.1.match_method', null)
            ->assertJsonPath('data.items.1.employee.id', $this->ani->id)
            ->assertJsonPath('data.items.1.origin_conversion.id', $this->conversionId)
            ->assertJsonPath('data.meta', ['page' => 1, 'per_page' => 20, 'total' => 2]);

        $this->getJson('/api/v1/machine-id-mappings?filter=manual')->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/machine-id-mappings?search=suryani')->assertJsonPath('data.counts.all', 1);
    }

    public function test_employee_options_are_ranked_by_name(): void
    {
        $this->getJson('/api/v1/machine-id-mappings/employee-options?machine_name=BUDI SANTOSO')
            ->assertOk()
            ->assertJsonPath('data.0.employee.id', $this->budi->id)
            ->assertJsonPath('data.0.similarity', 100);
    }

    public function test_sub_unit_admin_only_manages_pairs_of_managed_employees(): void
    {
        $mapping = MachineIdMapping::factory()->create(['machine_id' => '42', 'employee_id' => $this->budi->id]);
        $admin = $this->manageEmployees(User::factory()->subUnitAdmin(SubUnit::factory()->create())->create(), $this->ani);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/machine-id-mappings/{$mapping->id}", ['employee_id' => $this->ani->id, 'match_method' => 'manual_picked'])->assertForbidden();
        $this->getJson('/api/v1/machine-id-mappings')->assertJsonPath('data.counts', ['manual' => 0, 'auto' => 0, 'all' => 0]);
        $this->postJson('/api/v1/machine-id-mappings/bulk', ['conversion_id' => $this->conversionId, 'items' => [
            ['machine_id' => '42', 'employee_id' => $this->ani->id, 'match_method' => 'manual_picked'],
        ]])->assertForbidden();
    }
}
