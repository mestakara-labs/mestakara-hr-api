<?php

namespace Tests\Feature\Mobile;

use App\Enums\PayrollPeriodStatus;
use App\Models\Employee;
use App\Models\MobileNotification;
use App\Models\PayrollPeriod;
use App\Models\PayrollSnapshotRow;
use App\Models\PayslipReceipt;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\SelfService\PayslipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Slip upah di aplikasi (Bagian F6): terbit dari potret Daftar Upah yang dikunci, dibuka / diunduh dicatat.
 */
class PayslipTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private Employee $siti;

    private User $sitiAccount;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-18 09:00:00', 'Asia/Jakarta'));
        $this->siti = $this->employeeWithAssignment(SubUnit::factory()->create(), attributes: ['name' => 'Siti Rahmawati', 'registration_number' => 'C-0112']);
        $this->sitiAccount = $this->mobileAccount($this->siti);

        PayrollPeriod::query()->create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked, 'locked_at' => now()]);
        PayrollSnapshotRow::query()->create([
            'period' => '2026-10', 'employee_id' => $this->siti->id, 'registration_number' => 'C-0112', 'name' => 'Siti Rahmawati',
            'employment_status' => 'Karyawan Casual', 'position' => 'Pemetik Teh', 'sub_unit_name' => 'Kebun Kertamanah',
            'bank_name' => 'Bank Mandiri', 'account_number' => '1234567894821', 'account_name' => 'Siti Rahmawati', 'wage_type' => 'Harian',
            'hke' => 22, 'present_days' => 21, 'base_pay' => 4250000, 'regular_overtime_pay' => 270200, 'meal_allowance' => 525000,
            'gross' => 5045200, 'bpjs' => 170000, 'pph21' => 58700, 'unit' => 25000, 'deductions_total' => 253700, 'net' => 4791500,
        ]);
    }

    public function test_publish_then_employee_opens_and_downloads(): void
    {
        $this->assertSame(1, app(PayslipService::class)->publish('2026-10'));
        $this->assertSame(0, app(PayslipService::class)->publish('2026-10'));
        $this->assertTrue(MobileNotification::query()->where('user_id', $this->sitiAccount->id)->where('type', 'payslip_published')->exists());

        $headers = $this->mobileHeaders($this->sitiAccount);
        $this->withHeaders($headers)->getJson('/api/v1/mobile/payslips')
            ->assertOk()
            ->assertJsonPath('data.items.0.period', '2026-10')
            ->assertJsonPath('data.items.0.net_pay', 4791500)
            ->assertJsonPath('data.items.0.bank.account_masked', '•••• 4821')
            ->assertJsonPath('data.offline_allowed', false)
            ->assertJsonPath('data.draft_note', null);

        $this->withHeaders($headers)->getJson('/api/v1/mobile/payslips/2026-10')
            ->assertOk()
            ->assertJsonPath('data.earnings.0.label', 'Upah harian × 21 HK')
            ->assertJsonPath('data.employee.registration_number', 'C-0112');
        $this->assertNotNull(PayslipReceipt::query()->value('opened_at'));

        $this->withHeaders($headers)->get('/api/v1/mobile/payslips/2026-10/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull(PayslipReceipt::query()->value('downloaded_at'));

        $this->withHeaders($headers)->getJson('/api/v1/mobile/payslips/2026-11')->assertNotFound()->assertJsonPath('code', 'not_found');

        app(PayslipService::class)->unpublish('2026-10');
        $this->withHeaders($headers)->getJson('/api/v1/mobile/payslips')->assertJsonCount(0, 'data.items');
    }

    public function test_web_list_summary_and_amounts_need_payroll_ability(): void
    {
        app(PayslipService::class)->publish('2026-10');
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/payslips?period=2026-10&per_page=all')
            ->assertOk()
            ->assertJsonPath('data.items.0.status', 'published')
            ->assertJsonPath('data.items.0.net_pay', 4791500)
            ->assertJsonPath('data.items.0.employee.id', $this->siti->id)
            ->assertJsonStructure(['data' => ['items' => [['employee' => ['nik', 'sub_unit', 'placement_object_name', 'work_group_name'],
                'payroll_group_name', 'published_at']]]]);
        $this->getJson('/api/v1/payslips/summary?period=2026-10')
            ->assertOk()
            ->assertJsonPath('data.published', 1)
            ->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.no_account', 0);
        $this->getJson("/api/v1/payslips/2026-10/{$this->siti->id}")
            ->assertOk()
            ->assertJsonPath('data.net_pay', 4791500)
            ->assertJsonPath('data.receipt.status', 'published');
        $this->postJson('/api/v1/payslips/2026-10/notify')->assertOk()->assertJsonPath('data.notified', 1);

        // Saringan status banyak nilai, kirim ulang ke satu karyawan, PDF admin (desain v2 Tambahan I2).
        $this->getJson('/api/v1/payslips?period=2026-10&status[]=opened&status[]=published')->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/payslips?period=2026-10&status=downloaded,no_account')->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/v1/payslips?period=2026-10&status=hilang')->assertStatus(422);
        $this->postJson('/api/v1/payslips/2026-10/notify', ['employee_ids' => [$this->siti->id]])->assertOk()->assertJsonPath('data.notified', 1);
        $this->postJson('/api/v1/payslips/2026-10/notify', ['employee_ids' => ['tidak-ada']])->assertOk()->assertJsonPath('data.notified', 0);
        $response = $this->get("/api/v1/payslips/2026-10/{$this->siti->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('Slip Upah Siti Rahmawati 2026-10.pdf', (string) $response->headers->get('Content-Disposition'));
        $this->assertNull(PayslipReceipt::query()->value('downloaded_at'));
        $this->getJson("/api/v1/payslips/2026-09/{$this->siti->id}/pdf")->assertNotFound();

        // Admin Sub Unit tidak punya layanan-mandiri.atur.
        Auth::forgetGuards();
        Sanctum::actingAs(User::factory()->subUnitAdmin()->create());
        $this->getJson('/api/v1/payslips?period=2026-10')->assertForbidden();
    }
}
