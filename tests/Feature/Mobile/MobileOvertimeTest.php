<?php

namespace Tests\Feature\Mobile;

use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Models\EmployeeWageScheme;
use App\Models\MobileNotification;
use App\Models\OvertimeEntry;
use App\Models\Position;
use App\Models\SelfServiceRequest;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Lembur kolektif dari aplikasi (desain mobile 28 Nov 2026). Struktur:
 *   Asep (Asisten Kebun, BRM-3) → Budi (Mandor Kebun, BRM-4) → Dewi (Mandor Regu Petik, BRM-6) → Rina, Siti (Pemetik, BRM-6).
 * Hari uji: Kamis 5 Nov 2026 19:00 WIB; shift Pagi 08:00–16:00 pada 2–6 Nov.
 */
class MobileOvertimeTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private Employee $asep;

    private Employee $budi;

    private Employee $dewi;

    private Employee $rina;

    private Employee $siti;

    /** @var array<string, User> */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-05 19:00:00', 'Asia/Jakarta'));
        $subUnit = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $person = fn (string $name, string $title, int $brm, string $status = EmploymentStatus::Casual->value) => $this->employeeWithAssignment(
            $subUnit, $status, ['name' => $name],
            ['position_id' => Position::factory()->create(['title' => $title, 'brm_level' => $brm])->id, 'start_date' => '2026-01-01'],
        );
        $this->asep = $person('Asep Saepudin', 'Asisten Kebun', 3, EmploymentStatus::Permanent->value);
        $this->budi = $person('Budi Santoso', 'Mandor Kebun', 4, EmploymentStatus::Permanent->value);
        $this->dewi = $person('Dewi Lestari', 'Mandor Regu Petik', 6);
        $this->rina = $person('Rina Marlina', 'Pemetik Teh', 6, EmploymentStatus::Contract->value);
        $this->siti = $person('Siti Rahmawati', 'Pemetik Teh', 6);
        $this->linkSupervisor($this->budi, $this->asep);
        $this->linkSupervisor($this->dewi, $this->budi);
        $this->linkSupervisor($this->rina, $this->dewi);
        $this->linkSupervisor($this->siti, $this->dewi);
        foreach ([$this->asep, $this->budi, $this->dewi, $this->rina, $this->siti] as $employee) {
            $this->accounts[$employee->id] = $this->mobileAccount($employee);
            EmployeeWageScheme::query()->create([
                'employee_id' => $employee->id, 'wage_type' => 'Harian', 'base_salary' => 2_375_000, 'working_days' => 25, 'effective_date' => '2026-01-01',
            ]);
        }
        $this->workGroupWithSchedule($subUnit, [$this->dewi, $this->rina, $this->siti], ['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06']);
    }

    private function as(Employee $employee): static
    {
        Auth::forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders($this->mobileHeaders($this->accounts[$employee->id], 'hp-'.$employee->id));
    }

    private function submit(Employee $by, array $employees, array $override = []): TestResponse
    {
        return $this->as($by)->postJson('/api/v1/mobile/overtimes', [
            'employee_ids' => array_map(fn (Employee $employee) => $employee->id, $employees),
            'date' => '2026-11-04', 'start_time' => '17:00', 'end_time' => '19:00', 'description' => 'Menyelesaikan petik blok 12',
            ...$override,
        ]);
    }

    public function test_only_mandor_or_brm5_and_above_can_submit(): void
    {
        $this->as($this->dewi)->getJson('/api/v1/mobile/me')->assertJsonPath('data.capabilities.can_submit_overtime', true);
        $this->as($this->budi)->getJson('/api/v1/mobile/me')->assertJsonPath('data.capabilities.can_submit_overtime', true);
        $this->as($this->siti)->getJson('/api/v1/mobile/me')->assertJsonPath('data.capabilities.can_submit_overtime', false);

        $this->submit($this->siti, [$this->siti])->assertForbidden()->assertJsonPath('code', 'not_allowed');
        $this->as($this->siti)->getJson('/api/v1/mobile/overtimes/candidates?date=2026-11-04')->assertForbidden();
        // Atasan tidak bisa dipilih.
        $this->submit($this->dewi, [$this->dewi, $this->budi])->assertStatus(422)->assertJsonPath('code', 'not_allowed')
            ->assertJsonPath('data.employee_ids', [$this->budi->id]);
        $this->assertSame(0, SelfServiceRequest::query()->count());
    }

    public function test_candidates_list_self_and_subordinates_with_approval_flow_and_conflicts(): void
    {
        $this->submit($this->budi, [$this->rina])->assertCreated();

        $this->as($this->dewi)->getJson('/api/v1/mobile/overtimes/candidates?date=2026-11-04&start_time=17:00&end_time=19:00')
            ->assertOk()
            ->assertJsonPath('data.approval_flow.0.name', 'Budi Santoso')
            ->assertJsonPath('data.approval_flow.0.position_title', 'Mandor Kebun')
            ->assertJsonPath('data.approval_flow.1.name', 'Superadmin SDM')
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.name', 'Dewi Lestari')
            ->assertJsonPath('data.items.0.is_self', true)
            ->assertJsonPath('data.items.0.initials', 'DL')
            ->assertJsonPath('data.items.1.name', 'Rina Marlina')
            ->assertJsonPath('data.items.1.employment_status', 'Karyawan PKWT')
            ->assertJsonPath('data.items.1.conflict.reason', 'already_submitted')
            ->assertJsonPath('data.items.1.conflict.submitted_by.name', 'Budi Santoso')
            ->assertJsonPath('data.items.1.conflict.submitted_by.position_title', 'Mandor Kebun')
            ->assertJsonPath('data.items.1.conflict.status', 'pending')
            ->assertJsonPath('data.items.2.conflict', null);
    }

    public function test_conflict_creates_nothing_then_submit_without_that_employee(): void
    {
        $this->submit($this->budi, [$this->rina])->assertCreated();

        $this->submit($this->dewi, [$this->dewi, $this->rina, $this->siti])
            ->assertStatus(422)
            ->assertJsonPath('code', 'overtime_conflict')
            ->assertJsonPath('data.conflicts.0.employee_name', 'Rina Marlina')
            ->assertJsonPath('data.conflicts.0.submitted_by.name', 'Budi Santoso');
        $this->assertSame(1, SelfServiceRequest::query()->count());

        $batch = $this->submit($this->dewi, [$this->siti, $this->dewi])
            ->assertCreated()
            ->assertJsonPath('data.for_label', 'Saya + Siti Rahmawati')
            ->assertJsonPath('data.employee_count', 2)
            ->assertJsonPath('data.employees.0.name', 'Dewi Lestari')
            ->assertJsonPath('data.stage', 'pending_supervisor')
            ->json('data.batch_id');

        $this->assertSame(2, SelfServiceRequest::query()->where('batch_id', $batch)->count());
        $this->assertSame(2, SelfServiceRequest::query()->where('batch_id', $batch)->distinct()->count('number'));
        $this->assertTrue(MobileNotification::query()->where('user_id', $this->accounts[$this->budi->id]->id)->where('type', 'approval_new')->exists());
        $this->assertTrue(MobileNotification::query()->where('user_id', $this->accounts[$this->siti->id]->id)->where('type', 'overtime_submitted')->exists());
    }

    public function test_direct_supervisor_of_submitter_approves_and_superadmin_adjusts(): void
    {
        $batch = $this->submit($this->dewi, [$this->dewi, $this->siti])->json('data');
        $ids = array_column($batch['employees'], 'request_id');

        // Asep (atasan Budi) bukan atasan langsung pengaju.
        $this->as($this->asep)->postJson("/api/v1/mobile/approvals/{$ids[0]}/decision", ['decision' => 'approve'])->assertNotFound();
        // Dewi tidak memutuskan lembur Siti yang ia ajukan sendiri.
        $this->as($this->dewi)->getJson('/api/v1/mobile/approvals?status=pending')->assertJsonPath('data.summary.pending_overtime', 0);

        $this->as($this->budi)->getJson('/api/v1/mobile/approvals?status=pending')
            ->assertOk()
            ->assertJsonPath('data.summary.pending_overtime', 2)
            ->assertJsonPath('data.items.0.request.overtime.batch_id', $batch['batch_id'])
            ->assertJsonPath('data.items.0.request.overtime.batch_size', 2)
            ->assertJsonPath('data.items.0.request.overtime.submitted_by.name', 'Dewi Lestari');
        $this->as($this->budi)->postJson('/api/v1/mobile/approvals/decide-bulk', ['ids' => [...$ids, 'tidak-ada'], 'decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.decided', $ids)
            ->assertJsonPath('data.failed.0.code', 'not_found');
        $this->assertSame(['pending_hr', 'pending_hr'], SelfServiceRequest::query()->whereKey($ids)->pluck('status')->map->value->all());

        Auth::forgetGuards();
        $this->flushHeaders();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/overtime-requests/{$ids[1]}")
            ->assertOk()
            ->assertJsonPath('data.batch_id', $batch['batch_id'])
            ->assertJsonPath('data.submitted_by.name', 'Dewi Lestari');
        $this->postJson("/api/v1/overtime-requests/{$ids[1]}/approve", ['description' => 'Petik blok 12 saja'])
            ->assertStatus(422)->assertJsonValidationErrors('adjustment_reason');
        $this->postJson("/api/v1/overtime-requests/{$ids[1]}/approve", [
            'start' => '17:00', 'end' => '18:00', 'description' => 'Petik blok 12 saja', 'adjustment_reason' => 'Blok 13 batal', 'note_for_employee' => 'Disetujui 1 jam',
        ])->assertOk()->assertJsonPath('data.approved_description', 'Petik blok 12 saja');
        $this->postJson("/api/v1/overtime-requests/{$ids[0]}/reject", ['reason_code' => 'other', 'reason' => 'Tidak perlu'])->assertOk();

        // Pengaju melihat kiriman utuh.
        $this->as($this->dewi)->getJson('/api/v1/mobile/overtimes?month=2026-11')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.status', 'partial')
            ->assertJsonPath('data.items.0.is_mine', true)
            ->assertJsonPath('data.items.0.employees.0.status', 'rejected')
            ->assertJsonPath('data.items.0.employees.1.approved_start_time', '17:00')
            ->assertJsonPath('data.items.0.employees.1.approved_end_time', '18:00')
            ->assertJsonPath('data.items.0.employees.1.approved_hours', 1)
            ->assertJsonPath('data.items.0.employees.1.approved_description', 'Petik blok 12 saja')
            ->assertJsonPath('data.items.0.employees.1.is_adjusted', true)
            ->assertJsonPath('data.items.0.employees.1.note_for_employee', 'Disetujui 1 jam')
            ->assertJsonPath('data.summary.approved_hours', 0);

        // Karyawan yang diajukan hanya melihat barisnya; lemburnya dihitung di ringkasannya.
        $this->as($this->siti)->getJson('/api/v1/mobile/overtimes?month=2026-11')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonCount(1, 'data.items.0.employees')
            ->assertJsonPath('data.items.0.for_label', 'Saya')
            ->assertJsonPath('data.items.0.submitted_by.name', 'Dewi Lestari')
            ->assertJsonPath('data.items.0.is_mine', false)
            ->assertJsonPath('data.summary.approved_hours', 1);
        $this->as($this->siti)->getJson("/api/v1/mobile/overtimes/batches/{$batch['batch_id']}")->assertOk()->assertJsonCount(1, 'data.employees');
        $this->as($this->budi)->getJson("/api/v1/mobile/overtimes/batches/{$batch['batch_id']}")->assertOk()->assertJsonCount(2, 'data.employees');
        $this->as($this->rina)->getJson("/api/v1/mobile/overtimes/batches/{$batch['batch_id']}")->assertNotFound();
    }

    public function test_approved_overtime_replaced_by_admin_is_shown_as_adjusted_and_notified(): void
    {
        $id = $this->submit($this->dewi, [$this->siti])->json('data.employees.0.request_id');
        $this->as($this->budi)->postJson("/api/v1/mobile/approvals/{$id}/decision", ['decision' => 'approve'])->assertOk();

        Auth::forgetGuards();
        $this->flushHeaders();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/v1/overtime-requests/{$id}/approve", [])->assertOk();
        // Admin mencatat lembur reguler yang tumpang tindih: lembur mobile diganti (data terakhir berlaku).
        $this->postJson('/api/v1/overtime-entries', [
            'period' => '2026-11', 'employee_id' => $this->siti->id, 'overtime_type' => 'reguler', 'date' => '2026-11-04',
            'start_time' => '18:00', 'end_time' => '19:00', 'description' => 'Petik blok 12',
        ])->assertCreated();

        $this->assertTrue(MobileNotification::query()->where('user_id', $this->accounts[$this->siti->id]->id)->where('type', 'overtime_adjusted')->exists());
        $items = collect($this->as($this->siti)->getJson('/api/v1/mobile/overtimes?month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.summary.approved_hours', 1)   // hanya lembur admin yang berlaku
            ->json('data.items'));
        $request = $items->firstWhere('batch_id', '!=', null)['employees'][0];
        $this->assertSame(['approved', true, 'Disesuaikan oleh admin', true],
            [$request['status'], $request['is_adjusted'], $request['adjustment_reason'], $request['replaced_by_admin']]);
        $this->assertSame('admin', $items->firstWhere('batch_id', null)['source']);
    }

    public function test_proposal_overlapping_approved_or_recorded_regular_overtime_replaces_it_once_approved(): void
    {
        $approve = function (string $id): void {
            $this->as($this->budi)->postJson("/api/v1/mobile/approvals/{$id}/decision", ['decision' => 'approve'])->assertOk();
            Auth::forgetGuards();
            $this->flushHeaders();
            Sanctum::actingAs(User::factory()->create());
            $this->postJson("/api/v1/overtime-requests/{$id}/approve", [])->assertOk();
        };
        $first = $this->submit($this->dewi, [$this->siti])->json('data.employees.0.request_id');

        // Masih menunggu: tumpang tindih tetap ditolak.
        $this->submit($this->dewi, [$this->siti], ['start_time' => '18:00', 'end_time' => '20:00'])
            ->assertStatus(422)->assertJsonPath('data.conflicts.0.reason', 'already_submitted');

        $approve($first);
        OvertimeEntry::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-04', 'start_time' => '20:00', 'end_time' => '21:00',
            'duration_minutes' => 60, 'overtime_type' => 'dw', 'description' => 'Lembur DW', 'source' => 'manual',
        ]);

        // Sudah disetujui: boleh diajukan lagi; lembur DW yang tumpang tindih tetap menghalangi.
        $this->submit($this->dewi, [$this->siti], ['start_time' => '18:00', 'end_time' => '21:00'])
            ->assertStatus(422)->assertJsonPath('data.conflicts.0.reason', 'already_recorded');
        $second = $this->submit($this->dewi, [$this->siti], ['start_time' => '18:00', 'end_time' => '20:00'])
            ->assertCreated()->json('data.employees.0.request_id');

        // Disetujui: lembur pengajuan pertama diganti (referensi), yang terakhir berlaku.
        $approve($second);
        $this->assertSame(['18:00 mobile'], OvertimeEntry::query()->where('overtime_type', 'reguler')->get()
            ->map(fn (OvertimeEntry $entry) => substr($entry->start_time, 0, 5).' '.$entry->source->value)->all());
        $replaced = OvertimeEntry::onlyReplaced()->sole();
        $this->assertSame([SelfServiceRequest::findOrFail($first)->overtime_entry_id, 'mobile'], [$replaced->id, $replaced->replaced_by_source->value]);

        // Approval Lembur web: pengajuan pertama tetap approved, ditandai diganti pengajuan kedua.
        $secondNumber = SelfServiceRequest::findOrFail($second)->number;
        $this->getJson("/api/v1/overtime-requests/{$first}")->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.replaced.by_source', 'mobile')
            ->assertJsonPath('data.replaced.by_number', $secondNumber)
            ->assertJsonPath('data.replaced.by.id', auth()->id());
        $this->getJson("/api/v1/overtime-requests/{$second}")->assertOk()->assertJsonPath('data.replaced', null);
        $rows = collect($this->getJson('/api/v1/overtime-requests?date_from=2026-11-01&date_to=2026-11-30')->assertOk()->json('data.items'))->keyBy('id');
        $this->assertNotNull($rows[$first]['replaced']['replaced_at']);
        $this->assertNull($rows[$second]['replaced']);
        // Saringan status: approved = masih berlaku, replaced = sudah diganti, gabungan = semua yang disetujui.
        $ids = fn (string $query) => collect($this->getJson("/api/v1/overtime-requests?date_from=2026-11-01&date_to=2026-11-30&{$query}")->assertOk()->json('data.items'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$second], $ids('status[]=approved'));
        $this->assertSame([$first], $ids('status[]=replaced'));
        $this->assertSame(collect([$first, $second])->sort()->values()->all(), $ids('status[]=approved&status[]=replaced'));

        // Ringkasan: jumlah approved tetap 2, biaya disetujui hanya dari pengajuan kedua.
        $summary = $this->getJson('/api/v1/overtime-requests/summary?date_from=2026-11-01&date_to=2026-11-30')->assertOk()->json('data');
        $this->assertSame(2, $summary['by_status']['approved']['count']);
        $this->assertSame(SelfServiceRequest::findOrFail($second)->approved_cost, $summary['by_status']['approved']['estimated_cost']);
        $this->assertSame(1, collect($summary['approved_cost_by']['employment_status'])->sum('count'));
    }

    public function test_subordinate_proposals_show_batches_from_direct_subordinates(): void
    {
        $this->submit($this->dewi, [$this->dewi, $this->rina, $this->siti])->assertCreated();
        $this->submit($this->dewi, [$this->siti], ['date' => '2026-11-03', 'start_time' => '16:00', 'end_time' => '20:00'])->assertCreated();

        $this->as($this->budi)->getJson('/api/v1/mobile/overtimes/subordinate-proposals?month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.summary.total_hours', 10)
            ->assertJsonPath('data.summary.proposal_count', 2)
            ->assertJsonPath('data.summary.people_count', 4)
            ->assertJsonPath('data.summary.submitter_count', 1)
            ->assertJsonPath('data.summary.pending', 2)
            ->assertJsonPath('data.items.0.date', '2026-11-04')
            ->assertJsonPath('data.items.0.for_label', 'Dewi Lestari + 2 anggota')
            ->assertJsonPath('data.items.0.submitted_by.position_title', 'Mandor Regu Petik');
        // Hanya bawahan langsung: Asep tidak melihat usulan Dewi.
        $this->as($this->asep)->getJson('/api/v1/mobile/overtimes/subordinate-proposals?month=2026-11')->assertJsonPath('data.summary.proposal_count', 0);
    }

    public function test_organization_chart_climbs_to_top_of_sub_unit_with_direct_subordinates(): void
    {
        // Atasan Asep di sub unit lain tidak ikut.
        $regional = $this->employeeWithAssignment(SubUnit::factory()->create(), EmploymentStatus::Permanent->value, ['name' => 'Kepala Regional']);
        $this->linkSupervisor($this->asep, $regional);

        $this->as($this->dewi)->getJson('/api/v1/mobile/organization')
            ->assertOk()
            ->assertJsonPath('data.sub_unit_name', 'Kebun Kertamanah')
            ->assertJsonCount(2, 'data.supervisors')
            ->assertJsonPath('data.supervisors.0.name', 'Asep Saepudin')
            ->assertJsonPath('data.supervisors.0.badge', 'Tetap')
            ->assertJsonPath('data.supervisors.0.is_direct_supervisor', false)
            ->assertJsonPath('data.supervisors.1.name', 'Budi Santoso')
            ->assertJsonPath('data.supervisors.1.is_direct_supervisor', true)
            ->assertJsonPath('data.me.name', 'Dewi Lestari')
            ->assertJsonPath('data.me.badge', 'BRM-6')
            ->assertJsonPath('data.direct_subordinate_count', 2)
            ->assertJsonPath('data.subordinates.0.name', 'Rina Marlina')
            ->assertJsonPath('data.subordinates.0.badge', 'PKWT')
            ->assertJsonPath('data.subordinates.1.badge', 'Casual');
        $this->as($this->budi)->getJson('/api/v1/mobile/organization')->assertJsonPath('data.direct_subordinate_count', 1);
    }
}
