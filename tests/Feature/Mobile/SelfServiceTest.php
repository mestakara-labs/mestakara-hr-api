<?php

namespace Tests\Feature\Mobile;

use App\Enums\EmploymentStatus;
use App\Enums\OvertimeSource;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
use App\Models\AttendanceEventReview;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\MobileNotification;
use App\Models\OvertimeEntry;
use App\Models\PayrollPeriod;
use App\Models\SelfServiceRequest;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Layanan mandiri tahap 2 (Bagian F): izin & cuti, lembur, dinas luar, persetujuan atasan, verifikasi Admin SDM,
 * akumulasi (tanpa saldo), jenis & aturan pengajuan.
 * Hari uji: Senin 2 Nov 2026 09:00 WIB. Jadwal Pagi 08:00–16:00 pada hari kerja 2–20 Nov.
 */
class SelfServiceTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $subUnit;

    private Employee $siti;

    private Employee $dewi;

    private User $sitiAccount;

    private User $dewiAccount;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-11-02 09:00:00', 'Asia/Jakarta'));
        $this->subUnit = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->siti = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Siti Rahmawati']);
        $this->dewi = $this->employeeWithAssignment($this->subUnit, EmploymentStatus::Permanent->value, ['name' => 'Dewi Lestari']);
        $rina = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Rina Marlina']);
        $this->linkSupervisor($this->siti, $this->dewi);
        $this->linkSupervisor($rina, $this->dewi);
        $this->sitiAccount = $this->mobileAccount($this->siti);
        $this->dewiAccount = $this->mobileAccount($this->dewi);
        $this->admin = User::factory()->create(['name' => 'Admin SDM']);

        $workdays = [];
        for ($day = Carbon::parse('2026-11-02'); $day->lessThanOrEqualTo(Carbon::parse('2026-11-20')); $day->addDay()) {
            if (! $day->isWeekend()) {
                $workdays[] = $day->toDateString();
            }
        }
        $this->workGroupWithSchedule($this->subUnit, [$this->siti, $rina], $workdays, [$this->location()]);
    }

    private function asMobile(User $user): static
    {
        Auth::forgetGuards();

        return $this->withHeaders($this->mobileHeaders($user));
    }

    private function asAdmin(): static
    {
        Auth::forgetGuards();
        $this->flushHeaders();
        Sanctum::actingAs($this->admin);

        return $this;
    }

    private function type(string $name): LeaveType
    {
        return LeaveType::query()->where('name', $name)->firstOrFail();
    }

    private function submitLeave(array $override = []): TestResponse
    {
        return $this->asMobile($this->sitiAccount)->post('/api/v1/mobile/leave-requests', [
            'leave_type_id' => $this->type('Cuti Tahunan')->id, 'kind' => 'leave', 'type' => 'Cuti Tahunan',
            'start_date' => '2026-11-11', 'end_date' => '2026-11-13', 'all_day' => '1',
            'reason' => 'Menghadiri pernikahan saudara.', 'phone' => '0812', ...$override,
        ], ['Accept' => 'application/json']);
    }

    public function test_leave_flow_from_employee_to_supervisor_to_hr_fills_attendance(): void
    {
        $id = $this->submitLeave()
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.stage', 'pending_supervisor')
            ->assertJsonPath('data.duration_days', 3)
            ->json('data.id');
        $this->assertTrue(MobileNotification::query()->where('user_id', $this->dewiAccount->id)->where('type', 'approval_new')->exists());

        $this->asMobile($this->dewiAccount)->getJson('/api/v1/mobile/approvals')
            ->assertOk()
            ->assertJsonPath('data.summary.pending', 1)
            ->assertJsonPath('data.items.0.request.status', 'pending')
            ->assertJsonPath('data.items.0.employee.name', 'Siti Rahmawati');

        $this->asMobile($this->dewiAccount)->getJson("/api/v1/mobile/approvals/{$id}")
            ->assertOk()
            ->assertJsonMissingPath('data.leave_balance_before')
            ->assertJsonPath('data.team_availability.0.total', 2)
            ->assertJsonPath('data.team_availability.0.present', 1);

        $this->asMobile($this->dewiAccount)->postJson("/api/v1/mobile/approvals/{$id}/decision", ['decision' => 'reject'])
            ->assertStatus(422)->assertJsonPath('message', 'Alasan penolakan wajib diisi.');
        $this->asMobile($this->dewiAccount)->postJson("/api/v1/mobile/approvals/{$id}/decision", ['decision' => 'approve', 'note' => 'OK'])
            ->assertOk()
            ->assertJsonPath('data.request.status', 'approved');

        // Setelah atasan memutuskan, karyawan tidak bisa membatalkan.
        $this->asMobile($this->sitiAccount)->postJson("/api/v1/mobile/leave-requests/{$id}/cancel")
            ->assertStatus(422)->assertJsonPath('code', 'not_cancellable');

        $this->asAdmin()->getJson('/api/v1/leave-requests?status=pending_hr')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.meta.counts.by_type.leave', 1)
            ->assertJsonPath('data.items.0.summary', 'Cuti Tahunan · 3 hari')
            ->assertJsonPath('data.items.0.supervisor.decision', 'approved')
            ->assertJsonPath('data.items.0.supervisor.name', 'Dewi Lestari');

        $this->getJson("/api/v1/leave-requests/{$id}")
            ->assertOk()
            ->assertJsonPath('data.timeline.1.state', 'done')
            ->assertJsonPath('data.timeline.2.state', 'now')
            ->assertJsonPath('data.checks.0.ok', true)
            ->assertJsonPath('data.checks.0.message', 'Diajukan H-9 (batas minimal H-3).')
            ->assertJsonPath('data.leave_accumulation.this_request_days', 3);

        $this->postJson("/api/v1/leave-requests/{$id}/verify", ['note' => 'Lengkap'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $days = AttendanceDay::query()->where('employee_id', $this->siti->id)->orderBy('date')->get();
        $this->assertSame(['C', 'C', 'C'], $days->map(fn (AttendanceDay $day) => $day->status_code->value)->all());
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'pengajuan', 'entity_id' => $id]);
        $this->assertTrue(MobileNotification::query()->where('user_id', $this->sitiAccount->id)->where('type', 'request_approved')->exists());

        $this->asMobile($this->sitiAccount)->getJson('/api/v1/mobile/leave-summary')
            ->assertOk()
            ->assertJsonPath('data.leave_days_used', 3)
            ->assertJsonPath('data.by_type.0.name', 'Cuti Tahunan')
            ->assertJsonPath('data.min_notice_days', 3)
            ->assertJsonMissingPath('data.annual_remaining');
    }

    public function test_leave_rules_notice_attachment_hours_and_overlap(): void
    {
        $this->submitLeave(['start_date' => '2026-11-03', 'end_date' => '2026-11-03'])
            ->assertStatus(422)->assertJsonPath('code', 'too_late');

        $sick = ['leave_type_id' => $this->type('Sakit')->id, 'start_date' => '2026-11-02', 'end_date' => '2026-11-03', 'reason' => 'Demam'];
        $this->submitLeave($sick)->assertStatus(422)->assertJsonPath('code', 'attachment_required');
        $this->submitLeave([...$sick, 'attachment' => UploadedFile::fake()->create('surat-dokter.pdf', 200, 'application/pdf')])
            ->assertCreated()
            ->assertJsonPath('data.attachment_name', 'surat-dokter.pdf')
            ->assertJsonPath('data.duration_days', 2);

        $this->submitLeave([...$sick, 'attachment' => UploadedFile::fake()->create('lagi.pdf', 10, 'application/pdf')])
            ->assertStatus(422)->assertJsonPath('code', 'overlap');

        $this->submitLeave(['leave_type_id' => $this->type('Datang Terlambat')->id, 'start_date' => '2026-11-04', 'end_date' => '2026-11-04',
            'all_day' => '0', 'start_time' => '08:00', 'end_time' => '10:30', 'reason' => 'Antar anak'])
            ->assertCreated()
            ->assertJsonPath('data.all_day', false)
            ->assertJsonPath('data.duration_hours', 2.5);

        $this->submitLeave(['leave_type_id' => $this->type('Cuti Melahirkan')->id])
            ->assertStatus(422)->assertJsonPath('message', 'Jenis izin/cuti tidak aktif.');
    }

    public function test_cancel_while_pending(): void
    {
        $id = $this->submitLeave()->json('data.id');

        $this->asMobile($this->sitiAccount)->postJson("/api/v1/mobile/leave-requests/{$id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->asMobile($this->dewiAccount)->getJson('/api/v1/mobile/approvals?status=all')->assertJsonCount(0, 'data.items');
    }

    public function test_overtime_request_is_verified_into_overtime_entry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-05 19:00:00', 'Asia/Jakarta'));

        $this->asMobile($this->sitiAccount)->postJson('/api/v1/mobile/overtimes', ['date' => '2026-11-02', 'start_time' => '16:00', 'end_time' => '18:00', 'description' => 'Panen'])
            ->assertStatus(422)->assertJsonPath('code', 'too_late');
        $this->asMobile($this->sitiAccount)->postJson('/api/v1/mobile/overtimes', ['date' => '2026-11-05', 'start_time' => '16:00', 'end_time' => '16:50', 'description' => 'Panen'])
            ->assertStatus(422);

        $this->asMobile($this->sitiAccount)->postJson('/api/v1/mobile/overtimes', ['date' => '2026-11-04', 'start_time' => '15:00', 'end_time' => '17:00', 'description' => 'Panen'])
            ->assertStatus(422)->assertJsonPath('code', 'overtime_conflict')->assertJsonPath('data.conflicts.0.reason', 'overlap_shift');

        $id = $this->asMobile($this->sitiAccount)->postJson('/api/v1/mobile/overtimes', ['date' => '2026-11-04', 'start_time' => '16:00', 'end_time' => '18:00', 'description' => 'Angkut hasil petik'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.hours', 2)
            ->assertJsonPath('data.for_label', 'Saya')
            ->json('data.employees.0.request_id');

        $this->asMobile($this->dewiAccount)->postJson("/api/v1/mobile/approvals/{$id}/decision", ['decision' => 'approve'])->assertOk();
        $this->asAdmin()->getJson("/api/v1/leave-requests/{$id}")
            ->assertOk()
            ->assertJsonPath('data.overtime_recap.count', 0)
            ->assertJsonPath('data.overtime_recap.estimated_pay', null);
        $this->postJson("/api/v1/leave-requests/{$id}/verify")->assertOk();

        $entry = OvertimeEntry::query()->where('employee_id', $this->siti->id)->firstOrFail();
        $this->assertSame(OvertimeSource::Mobile, $entry->source);
        $this->assertSame(120, $entry->duration_minutes);

        $this->asMobile($this->sitiAccount)->getJson('/api/v1/mobile/overtimes?month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.items.0.status', 'approved')
            ->assertJsonPath('data.items.0.source', 'mobile')
            ->assertJsonPath('data.items.0.employees.0.approved_start_time', '16:00')
            ->assertJsonPath('data.items.0.employees.0.approved_hours', 2)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.summary.approved_hours', 2);
    }

    public function test_verify_is_refused_when_period_locked_and_bulk_reports_failures(): void
    {
        $id = $this->submitLeave()->json('data.id');
        $this->asMobile($this->dewiAccount)->postJson("/api/v1/mobile/approvals/{$id}/decision", ['decision' => 'approve']);
        $pendingSupervisor = $this->submitLeave(['start_date' => '2026-11-18', 'end_date' => '2026-11-18'])->json('data.id');
        PayrollPeriod::query()->create(['period' => '2026-11', 'status' => PayrollPeriodStatus::Locked]);

        $this->asAdmin()->postJson('/api/v1/leave-requests/verify-bulk', ['ids' => [$id, $pendingSupervisor]])
            ->assertOk()
            ->assertJsonPath('data.verified', [])
            ->assertJsonPath('data.failed.0.message', 'Periode upah 2026-11 sudah dikunci')
            ->assertJsonPath('data.failed.1.id', $pendingSupervisor);

        $this->postJson("/api/v1/leave-requests/{$id}/reject", ['reason_code' => 'team_short', 'reason' => 'Tim kurang orang'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.timeline.2.state', 'rejected');
    }

    public function test_web_list_excludes_overtime_and_has_flow_and_uniform_employee(): void
    {
        $leave = $this->submitLeave()->json('data.id');
        $this->asMobile($this->dewiAccount)->postJson("/api/v1/mobile/approvals/{$leave}/decision", ['decision' => 'approve'])->assertOk();
        $this->submitLeave(['start_date' => '2026-11-18', 'end_date' => '2026-11-18']);
        Carbon::setTestNow(Carbon::parse('2026-11-05 19:00:00', 'Asia/Jakarta'));
        $this->asMobile($this->sitiAccount)->postJson('/api/v1/mobile/overtimes', ['date' => '2026-11-04', 'start_time' => '16:00', 'end_time' => '18:00', 'description' => 'Angkut'])
            ->assertCreated();

        $this->asAdmin()->getJson('/api/v1/leave-requests?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 2)
            ->assertJsonMissingPath('data.meta.counts.by_type.overtime')
            ->assertJsonPath('data.meta.counts.by_type.leave', 2)
            ->assertJsonPath('data.items.0.employee.sub_unit.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.items.0.employee.nik', $this->siti->nik);
        $this->getJson('/api/v1/leave-requests?date_from=2026-11-12&date_to=2026-11-12')->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/leave-requests?type=overtime')->assertStatus(422);

        $this->getJson('/api/v1/leave-requests/summary?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.pending_supervisor', 1)
            ->assertJsonPath('data.flow', [
                'submitted' => 2, 'pending_supervisor' => 1, 'pending_supervisor_overdue' => 1, 'pending_hr' => 1, 'approved' => 0,
                'rejected' => 0, 'rejected_by_supervisor' => 0, 'rejected_by_hr' => 0, 'avg_process_days' => null,
            ]);

        $this->postJson('/api/v1/leave-requests/verify-bulk', ['ids' => [$leave]])
            ->assertOk()
            ->assertJsonPath('data.approved', [['id' => $leave]]);
        $this->getJson("/api/v1/leave-requests/{$leave}")->assertJsonPath('data.timeline.2.step', 'Verifikasi Superadmin');
        $this->getJson('/api/v1/leave-requests/summary?date_from=2026-11-01&date_to=2026-11-30')
            ->assertJsonPath('data.flow.approved', 1)
            ->assertJsonPath('data.flow.avg_process_days', 3.4);
    }

    public function test_web_list_columns_filters_sort_and_export(): void
    {
        $decided = $this->submitLeave()->json('data.id');
        $this->asMobile($this->dewiAccount)->postJson("/api/v1/mobile/approvals/{$decided}/decision", ['decision' => 'approve'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-02 10:00:00', 'Asia/Jakarta'));
        $waiting = $this->submitLeave(['start_date' => '2026-11-18', 'end_date' => '2026-11-18'])->json('data.id');

        $this->asAdmin()->getJson('/api/v1/leave-requests?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $waiting)
            ->assertJsonPath('data.items.0.submitted_at', '2026-11-02T10:00:00+07:00')
            ->assertJsonPath('data.items.0.duration', ['days' => 1, 'hours' => null])
            ->assertJsonPath('data.items.1.duration', ['days' => 3, 'hours' => null]);
        $this->getJson('/api/v1/leave-requests?sort=start_date')->assertJsonPath('data.items.0.id', $decided);

        $this->getJson('/api/v1/leave-requests?supervisor_decision[]=pending')->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.id', $waiting);
        $this->getJson('/api/v1/leave-requests?supervisor_decision=approved,rejected')->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/leave-requests?status=pending_hr,approved')->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.id', $decided);
        $this->getJson('/api/v1/leave-requests?type[]=leave&type[]=permit')->assertJsonPath('data.meta.total', 2);
        $this->getJson('/api/v1/leave-requests?supervisor_name[]=Dewi%20Lestari')->assertJsonPath('data.meta.total', 2);
        $this->getJson('/api/v1/leave-requests?supervisor_name[]=Orang%20Lain')->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/v1/leave-requests?sub_unit_ids[]='.$this->subUnit->id)->assertJsonPath('data.meta.total', 2);
        $this->getJson('/api/v1/leave-requests?work_group_name[]=Regu%20Tidak%20Ada')->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/v1/leave-requests?sort=duration')->assertStatus(422);

        $response = $this->get('/api/v1/leave-requests/export?date_from=2026-11-01&date_to=2026-11-30')->assertOk();
        $this->assertStringContainsString('Approval Izin Cuti 2026-11-01 sd 2026-11-30.xlsx', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_field_duty_waits_for_approval_before_counting(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 07:55:00', 'Asia/Jakarta'));
        $this->asMobile($this->sitiAccount)->postJson('/api/v1/mobile/attendance-events', ['events' => [[
            'id' => (string) Str::uuid(), 'event_type' => 'clock_in', 'device_time' => '2026-11-03T07:55:00+07:00',
            'latitude' => -6.9, 'longitude' => 107.5, 'accuracy_m' => 15, 'is_offline' => false, 'attendance_mode' => 'field_duty',
            'field_duty' => ['destination' => 'Dinas Pertanian Cianjur', 'agenda' => 'Rapat panen', 'estimated_end' => '15:00'],
        ]]])->assertOk()
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.0.needs_approval', true)
            ->assertJsonPath('data.0.flags', ['field_duty']);

        $request = SelfServiceRequest::query()->where('type', 'field_duty')->firstOrFail();
        $this->assertSame(0, AttendanceDay::query()->count());

        $this->asMobile($this->dewiAccount)->postJson("/api/v1/mobile/approvals/{$request->id}/decision", ['decision' => 'approve'])->assertOk();
        $this->asAdmin()->getJson("/api/v1/leave-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.summary', 'Dinas Luar · Dinas Pertanian Cianjur')
            ->assertJsonPath('data.field_duty_location.accuracy_m', 15);
        $this->postJson("/api/v1/leave-requests/{$request->id}/verify")->assertOk();

        $this->assertSame('reviewed', AttendanceEventReview::query()->value('status')->value);
        $this->assertSame('K', AttendanceDay::query()->value('status_code')->value);
    }

    public function test_non_casual_has_no_self_service_and_non_supervisor_cannot_approve(): void
    {
        $this->asMobile($this->dewiAccount)->getJson('/api/v1/mobile/leave-summary')
            ->assertForbidden()->assertJsonPath('code', 'not_allowed');
        $this->asMobile($this->sitiAccount)->getJson('/api/v1/mobile/approvals')
            ->assertForbidden()->assertJsonPath('code', 'not_approver');
    }

    public function test_leave_types_settings_and_recap_for_admin(): void
    {
        $this->asAdmin()->getJson('/api/v1/leave-types')->assertOk()->assertJsonCount(7, 'data');

        $created = $this->postJson('/api/v1/leave-types', [
            'group' => 'permit', 'name' => 'Duka', 'attendance_code' => 'I', 'unit' => 'day', 'attachment_rule' => 'none', 'is_active' => true,
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'jenis-izin-cuti', 'entity_id' => $created, 'action' => 'dibuat']);
        $this->deleteJson("/api/v1/leave-types/{$created}")->assertOk();

        $id = $this->submitLeave()->json('data.id');
        $this->asAdmin()->deleteJson('/api/v1/leave-types/'.$this->type('Cuti Tahunan')->id)->assertStatus(422);

        $this->putJson('/api/v1/request-settings', [
            'eligible_employment_statuses' => ['Karyawan Casual', 'Karyawan Daily Worker'], 'leave_min_notice_days' => 5,
            'attachment_max_mb' => 2, 'employee_cancel_rule' => 'while_pending', 'overtime_record_max_days_after' => 2,
            'overtime_min_start_after_shift_minutes' => null, 'supervisor_reminder_days' => 2, 'payslip_auto_publish' => true,
            'payslip_offline_allowed' => false,
        ])->assertOk()->assertJsonPath('data.leave_min_notice_days', 5);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'aturan-pengajuan', 'action' => 'diubah']);

        $this->getJson('/api/v1/leave-recap?year=2026&per_page=all')
            ->assertOk()
            ->assertJsonPath('data.meta.year', 2026)
            ->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.items.1.employee.name', 'Siti Rahmawati')
            ->assertJsonPath('data.items.1.pending_days', 3);

        Auth::forgetGuards();
        Sanctum::actingAs(User::factory()->subUnitAdmin($this->subUnit)->create());
        $this->getJson('/api/v1/leave-types')->assertForbidden();
        $this->getJson('/api/v1/leave-requests')->assertForbidden();
        $this->assertNotNull($id);
    }

    public function test_supervisor_reminder_after_configured_days(): void
    {
        $this->submitLeave();
        Carbon::setTestNow(Carbon::parse('2026-11-05 07:00:00', 'Asia/Jakarta'));

        $this->artisan('hr:remind-supervisors')->assertSuccessful();
        $this->artisan('hr:remind-supervisors')->assertSuccessful();

        $this->assertSame(1, MobileNotification::query()->where('type', 'approval_reminder')->count());
    }
}
