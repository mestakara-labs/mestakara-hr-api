<?php

namespace Tests\Feature\Attendance;

use App\Enums\PayrollPeriodStatus;
use App\Models\Employee;
use App\Models\MobileNotification;
use App\Models\OvertimeEntry;
use App\Models\PayrollPeriod;
use App\Models\Position;
use App\Models\PositionAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengujian ubah lembur per baris oleh admin (POST / PUT / DELETE /overtime-entries): hasilnya bersumber manual,
 * aturan sama dengan impor Tahap 2, dan setiap perubahan tercatat di jejak. Hari ini 20 Oktober 2026.
 */
class OvertimeEntryManualTest extends TestCase
{
    use AttendanceTestHelpers, RefreshDatabase;

    private Employee $ani;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        Sanctum::actingAs(User::factory()->create(['name' => 'Admin SDM']));
        $this->ani = $this->casual('Ani', '7761');
        PositionAssignment::factory()->for($this->ani)->for(Position::factory()->state(['title' => 'Pelaksana Wahana']))->create(['start_date' => '2026-01-01']);
    }

    public function test_create_manual_entry_with_warnings_and_last_editor(): void
    {
        $this->storeCode($this->ani, '2026-10-07', 'L');

        $this->postJson('/api/v1/overtime-entries', $this->payload(['date' => '2026-10-07', 'start_time' => '22:00', 'end_time' => '03:00']))
            ->assertCreated()
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.duration_minutes', 300)
            ->assertJsonPath('data.crosses_midnight', true)
            ->assertJsonPath('data.position', 'Pelaksana Wahana')
            ->assertJsonPath('data.warnings', ['Lebih dari 4 jam lembur pada tanggal ini (5 jam)', 'Tanggal ini berkode L (Libur) di daftar hadir'])
            ->assertJsonPath('data.updated_by.name', 'Admin SDM')
            ->assertJsonPath('data.updated_by.role', 'Superadmin')
            ->assertJsonPath('data.updated_by.sub_unit_name', null)
            ->assertJsonStructure(['data' => ['updated_at']]);
        $this->assertFalse(Schema::hasTable('overtime_entry_changes'));   // tanpa riwayat perubahan
    }

    public function test_create_rejects_overlap_blocked_day_and_other_period(): void
    {
        $this->storeOvertime($this->ani, '2026-10-06', '17:00', '19:00', 'dw', 'rekomendasi_sistem');
        $this->storeCode($this->ani, '2026-10-08', 'S');

        $this->postJson('/api/v1/overtime-entries', $this->payload(['date' => '2026-10-06', 'start_time' => '18:00', 'end_time' => '20:00']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', 'Tumpang tindih dengan Lembur DW 17:00–19:00');
        $this->postJson('/api/v1/overtime-entries', $this->payload(['date' => '2026-10-08']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', 'Tanggal ini berkode S (Sakit) di daftar hadir');
        $this->postJson('/api/v1/overtime-entries', $this->payload(['date' => '2026-09-30']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', 'Tanggal di luar periode Oktober 2026');
    }

    public function test_create_overlapping_same_type_from_another_source_replaces_it(): void
    {
        User::factory()->create(['employee_id' => $this->ani->id, 'is_active' => true]);
        $excel = $this->storeOvertime($this->ani, '2026-10-06', '17:00', '19:00');
        $mobile = $this->storeOvertime($this->ani, '2026-10-06', '19:00', '20:00', 'reguler', 'mobile');

        $this->postJson('/api/v1/overtime-entries', $this->payload(['date' => '2026-10-06', 'start_time' => '18:00', 'end_time' => '20:00']))
            ->assertCreated()
            ->assertJsonPath('data.source', 'manual');

        // Excel & mobile yang tumpang tindih jadi referensi (tidak dihapus, tidak dihitung).
        foreach ([$excel, $mobile] as $old) {
            $old = OvertimeEntry::withReplaced()->findOrFail($old->id);
            $this->assertTrue($old->isReplaced());
            $this->assertSame('manual', $old->replaced_by_source->value);
        }
        $this->assertSame(['18:00'], OvertimeEntry::query()->pluck('start_time')->map(fn (string $time) => substr($time, 0, 5))->all());
        // Karyawan diberi tahu lembur mobilenya disesuaikan admin.
        $this->assertSame(1, MobileNotification::query()->where('type', 'overtime_adjusted')->count());
    }

    public function test_create_overlapping_manual_entry_of_the_same_type_is_still_rejected(): void
    {
        $this->storeOvertime($this->ani, '2026-10-06', '17:00', '19:00', 'reguler', 'manual');

        $this->postJson('/api/v1/overtime-entries', $this->payload(['date' => '2026-10-06', 'start_time' => '18:00', 'end_time' => '20:00']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', 'Tumpang tindih dengan Lembur Reguler 17:00–19:00');
        $this->assertSame(0, OvertimeEntry::onlyReplaced()->count());
    }

    public function test_update_turns_excel_or_recommendation_row_into_manual_with_last_editor(): void
    {
        $entry = $this->storeOvertime($this->ani, '2026-10-06', '17:00', '18:00', 'dw', 'rekomendasi_sistem');
        $editor = User::factory()->create(['name' => 'Admin Kedua']);
        Sanctum::actingAs($editor);

        $this->putJson("/api/v1/overtime-entries/{$entry->id}", [
            'date' => '2026-10-06', 'start_time' => '17:00', 'end_time' => '19:30', 'description' => 'Persiapan acara',
        ])->assertOk()
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.duration_minutes', 150)
            ->assertJsonPath('data.updated_by.name', 'Admin Kedua');
        $this->assertSame($editor->id, $entry->fresh()->updated_by);
    }

    public function test_delete_needs_no_reason(): void
    {
        $entry = $this->storeOvertime($this->ani, '2026-10-06', '17:00', '18:00');

        $this->deleteJson("/api/v1/overtime-entries/{$entry->id}")->assertOk();

        $this->assertFalse(OvertimeEntry::whereKey($entry->id)->exists());
    }

    public function test_locked_period_rejects_create_update_and_delete(): void
    {
        $entry = $this->storeOvertime($this->ani, '2026-10-06', '17:00', '18:00');
        PayrollPeriod::create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked]);
        $message = 'Periode upah Oktober 2026 sudah dikunci. Absensi & lembur bulan itu tidak bisa diubah.';

        $this->postJson('/api/v1/overtime-entries', $this->payload())->assertUnprocessable()->assertJsonPath('errors.period.0', $message);
        $this->putJson("/api/v1/overtime-entries/{$entry->id}", $this->payload())->assertUnprocessable()->assertJsonPath('errors.period.0', $message);
        $this->deleteJson("/api/v1/overtime-entries/{$entry->id}")->assertUnprocessable()->assertJsonPath('errors.period.0', $message);
        $this->assertTrue(OvertimeEntry::whereKey($entry->id)->exists());
    }

    private function payload(array $overrides = []): array
    {
        return [
            'period' => '2026-10', 'employee_id' => $this->ani->id, 'overtime_type' => 'reguler', 'date' => '2026-10-05',
            'start_time' => '17:00', 'end_time' => '19:00', 'description' => 'Persiapan acara',
            ...$overrides,
        ];
    }
}
