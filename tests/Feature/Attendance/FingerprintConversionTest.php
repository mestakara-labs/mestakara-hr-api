<?php

namespace Tests\Feature\Attendance;

use App\Enums\PayrollPeriodStatus;
use App\Models\Employee;
use App\Models\FingerprintConversion;
use App\Models\MachineIdMapping;
use App\Models\PayrollPeriod;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Konversi Finger Print: unggah file mesin -> draf, galat berkode, ganti draf, riwayat + KPI, detail, pencocokan
 * ID mesin (No. Registrasi persis, pasangan tersimpan, nama berbeda, tidak dikenal, dilewati), saran karyawan,
 * dan cakupan Admin Sub Unit.
 */
class FingerprintConversionTest extends TestCase
{
    use AttendanceTestHelpers, FingerprintTestHelpers, RefreshDatabase;

    private Employee $ani;

    private Employee $budi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        Storage::fake(config('hr.file_disk'));
        Sanctum::actingAs(User::factory()->create(['name' => 'Admin SDM']));
        $this->ani = $this->casual('ANI SURYANI', '1218');
        $this->budi = $this->casual('BUDI SANTOSO', '076267');
    }

    public function test_upload_reads_the_file_into_a_draft(): void
    {
        $response = $this->uploadFingerprint([
            ['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => ['2026-10-02' => ['06:19', '14:13'], '2026-10-03' => ['06:14']]],
            ['machine_id' => '99', 'machine_name' => 'TAMU', 'scans' => []],
        ])->assertCreated();

        $response->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.period', '2026-10')
            ->assertJsonPath('data.employee_category', 'casual')
            ->assertJsonPath('data.file_period_start', '2026-10-01')
            ->assertJsonPath('data.file_period_end', '2026-10-31')
            ->assertJsonPath('data.printed_at', '2026-11-01')
            ->assertJsonPath('data.period_matches', true)
            ->assertJsonPath('data.machine_id_count', 2)
            ->assertJsonPath('data.ids_with_scan', 1)
            ->assertJsonPath('data.total_scans', 3)
            ->assertJsonPath('data.needs_action', false)
            ->assertJsonPath('data.raw_preview.0.machine_id', '1218')
            ->assertJsonPath('data.raw_preview.0.days', [[], ['06:19', '14:13'], ['06:14'], [], []])
            ->assertJsonPath('data.apply_result', null);

        $conversion = FingerprintConversion::sole();
        Storage::disk(config('hr.file_disk'))->assertExists($conversion->file_path);
        $this->assertSame(2, $conversion->scans()->count());
    }

    public function test_rejects_a_file_of_another_period_with_its_month(): void
    {
        $this->uploadFingerprint([['machine_id' => '1218']], start: '2026-09-01', end: '2026-09-30')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'period_mismatch')
            ->assertJsonPath('file_period', '2026-09')
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.file.0', 'File ini untuk periode September 2026, bukan Oktober 2026. Pilih periode yang sesuai atau unggah file periode Oktober 2026.');

        $this->assertSame(0, FingerprintConversion::count());
    }

    public function test_rejects_a_file_that_is_not_a_machine_report(): void
    {
        $this->post('/api/v1/fingerprint-conversions', [
            'file' => UploadedFile::fake()->createWithContent('absen.csv', "Nama,Tanggal\nAni,1\n"),
            'period' => '2026-10',
            'employee_category' => 'casual',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'file_not_recognized')
            ->assertJsonMissingPath('file_period');
    }

    public function test_rejects_a_locked_period(): void
    {
        PayrollPeriod::create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked]);

        $this->uploadFingerprint([['machine_id' => '1218']])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'period_locked')
            ->assertJsonPath('errors.period.0', fn (string $message) => str_contains($message, 'dikunci'));
    }

    public function test_validates_category_and_file_type(): void
    {
        $this->uploadFingerprint([['machine_id' => '1']], category: 'permanent_pkwt')
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_category.0', 'Kelompok harus Casual, Daily Worker, atau Semua karyawan');

        $this->post('/api/v1/fingerprint-conversions', [
            'file' => UploadedFile::fake()->create('absen.pdf', 10),
            'period' => '2026-10',
            'employee_category' => 'casual',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'Format file harus XLS, XLSX, atau CSV (ekspor laporan Daftar Catatan)');
    }

    public function test_replace_deletes_the_previous_draft_and_its_file(): void
    {
        $first = $this->uploadFingerprint([['machine_id' => '1218']])->json('data');
        $path = FingerprintConversion::findOrFail($first['id'])->file_path;

        $this->uploadFingerprint([['machine_id' => '1218']], extra: ['replace_conversion_id' => $first['id']])->assertCreated();

        $this->assertNull(FingerprintConversion::find($first['id']));
        $this->assertSame(1, FingerprintConversion::count());
        Storage::disk(config('hr.file_disk'))->assertMissing($path);
    }

    public function test_replace_only_accepts_a_draft_of_the_same_period_and_category(): void
    {
        $applied = FingerprintConversion::factory()->applied()->create();
        $otherCategory = FingerprintConversion::factory()->create(['employee_category' => 'daily_worker']);

        foreach ([$applied->id, $otherCategory->id, (string) Str::uuid()] as $id) {
            $this->uploadFingerprint([['machine_id' => '1218']], extra: ['replace_conversion_id' => $id])
                ->assertUnprocessable()
                ->assertJsonPath('code', 'invalid_replace')
                ->assertJsonPath('errors.replace_conversion_id.0', 'Draf yang akan diganti tidak ditemukan, sudah diterapkan, atau berbeda periode / kelompok.');
        }
        $this->assertSame(2, FingerprintConversion::count());
    }

    public function test_matches_registration_number_exactly_and_reports_every_result(): void
    {
        $dw = $this->casual('DEDI DW', '3001', 'Karyawan Daily Worker');
        $mapped = $this->casual('CITRA LESTARI', '5555');
        MachineIdMapping::factory()->create(['machine_id' => '700', 'employee_id' => $mapped->id]);
        MachineIdMapping::factory()->ignored()->create(['machine_id' => '800']);
        $scan = ['2026-10-02' => ['07:00', '15:00']];

        $id = $this->uploadFingerprint([
            ['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => $scan],          // cocok No. Reg
            ['machine_id' => '76267', 'machine_name' => 'BUDI SANTOSO', 'scans' => $scan],        // nol di depan tidak dibuang
            ['machine_id' => '700', 'machine_name' => 'CITRA', 'scans' => $scan],                 // pasangan tersimpan
            ['machine_id' => '800', 'machine_name' => 'UJI MESIN', 'scans' => $scan],             // diabaikan
            ['machine_id' => '3001', 'machine_name' => 'DEDI DW', 'scans' => $scan],              // bukan Casual
            ['machine_id' => '5555', 'machine_name' => 'CITRA LESTARI', 'scans' => []],           // tanpa scan
        ])->json('data.id');

        $response = $this->getJson("/api/v1/fingerprint-conversions/{$id}/matches")->assertOk();

        $this->assertSame(
            ['1218' => 'auto_registration', '76267' => 'unknown', '700' => 'saved_mapping', '800' => 'ignored', '3001' => 'skipped_not_in_category', '5555' => 'skipped_no_scan'],
            collect($response->json('data.rows'))->pluck('result', 'machine_id')->all(),
        );
        $response->assertJsonPath('data.rows.0.employee', [
            'id' => $this->ani->id, 'name' => 'ANI SURYANI', 'registration_number' => '1218',
            'employment_status' => 'Karyawan Casual', 'sub_unit_name' => null, 'position_name' => null,
        ])->assertJsonPath('data.rows.0.scan_days', 1)
            ->assertJsonPath('data.rows.2.employee.id', $mapped->id)
            ->assertJsonPath('data.summary.auto_count', 1)
            ->assertJsonPath('data.summary.unknown_count', 1)
            ->assertJsonPath('data.summary.saved_mapping_count', 1)
            ->assertJsonPath('data.summary.ignored_count', 1)
            ->assertJsonPath('data.summary.skipped_not_in_category_count', 1)
            ->assertJsonPath('data.summary.skipped_no_scan_count', 1)
            // Budi (tidak tercocokkan) tanpa absen mobile.
            ->assertJsonPath('data.summary.without_fingerprint', ['with_mobile' => 0, 'without_data' => 1]);

        $this->getJson("/api/v1/fingerprint-conversions/{$id}")
            ->assertJsonPath('data.needs_action', true)
            ->assertJsonPath('data.action_count', 1);
        $this->assertNotNull($dw);
    }

    public function test_truncated_machine_name_matches_but_a_different_name_needs_confirmation(): void
    {
        $this->casual('MUHAMMAD EZA FAHREZI', '1303');
        $id = $this->uploadFingerprint([
            ['machine_id' => '1303', 'machine_name' => 'MUHAMMAD EZA FA', 'scans' => ['2026-10-01' => ['08:59']]],
            ['machine_id' => '1218', 'machine_name' => 'YANTO ANGGARA', 'scans' => ['2026-10-01' => ['06:19']]],
        ])->json('data.id');

        $results = collect($this->getJson("/api/v1/fingerprint-conversions/{$id}/matches")->json('data.rows'))->pluck('result', 'machine_id');

        $this->assertSame(['1303' => 'auto_registration', '1218' => 'name_mismatch'], $results->all());
    }

    public function test_suggestions_rank_active_employees_of_the_category_by_name_similarity(): void
    {
        $this->casual('BUDI SANTOSA', '9100');
        $this->casual('DEDI DW', '3001', 'Karyawan Daily Worker');
        $id = $this->uploadFingerprint([['machine_id' => '42', 'machine_name' => 'BUDI SANTOSO', 'scans' => ['2026-10-01' => ['07:00']]]])->json('data.id');

        $suggestions = $this->getJson("/api/v1/fingerprint-conversions/{$id}/suggestions?machine_id=42")->assertOk()->json('data');

        $this->assertSame(['BUDI SANTOSO', 'BUDI SANTOSA', 'ANI SURYANI'], array_column(array_column($suggestions, 'employee'), 'name'));
        $this->assertSame(100, $suggestions[0]['similarity']);

        $this->getJson("/api/v1/fingerprint-conversions/{$id}/suggestions?machine_id=42&search=9100")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.employee.registration_number', '9100');
        $this->getJson("/api/v1/fingerprint-conversions/{$id}/suggestions?machine_id=404")->assertNotFound();
    }

    public function test_history_without_category_lists_casual_and_daily_worker_with_summed_kpi(): void
    {
        $this->casual('DEDI DW', '3001', 'Karyawan Daily Worker');
        $this->uploadFingerprint([['machine_id' => '42', 'machine_name' => 'TIDAK DIKENAL', 'scans' => ['2026-10-02' => ['07:00']]]])->assertCreated();
        $this->uploadFingerprint([['machine_id' => '43', 'machine_name' => 'TIDAK DIKENAL', 'scans' => ['2026-10-02' => ['07:00']]]], category: 'daily_worker')->assertCreated();

        $this->getJson('/api/v1/fingerprint-conversions?period=2026-10')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.kpi.conversions', 2)
            ->assertJsonPath('data.kpi.active_employees', 3)
            ->assertJsonPath('data.kpi.unknown_ids', 2)
            ->assertJsonPath('data.kpi.needs_action', 2);

        $this->getJson('/api/v1/fingerprint-conversions?period=2026-10&employee_category=permanent_pkwt')
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_category.0', 'Kelompok harus Casual, Daily Worker, atau Semua karyawan');
    }

    public function test_history_lists_conversions_with_kpi(): void
    {
        $draft = $this->uploadFingerprint([
            ['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => ['2026-10-02' => ['07:00']]],
            ['machine_id' => '42', 'machine_name' => 'TIDAK DIKENAL', 'scans' => ['2026-10-02' => ['07:00']]],
        ])->json('data.id');
        FingerprintConversion::factory()->create(['employee_category' => 'daily_worker']);

        $response = $this->getJson('/api/v1/fingerprint-conversions?period=2026-10&employee_category=casual')->assertOk();

        $response->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $draft)
            ->assertJsonPath('data.items.0.needs_action', true)
            ->assertJsonPath('data.items.0.action_count', 1)
            ->assertJsonPath('data.items.0.uploaded_by.name', 'Admin SDM')
            ->assertJsonPath('data.meta', ['page' => 1, 'per_page' => 20, 'total' => 1])
            ->assertJsonPath('data.kpi.conversions', 1)
            ->assertJsonPath('data.kpi.drafts', 1)
            ->assertJsonPath('data.kpi.applied', 0)
            ->assertJsonPath('data.kpi.active_employees', 2)
            ->assertJsonPath('data.kpi.needs_action', 1)
            ->assertJsonPath('data.kpi.unknown_ids', 1);
    }

    public function test_sub_unit_admin_sees_only_own_conversions_and_managed_employees(): void
    {
        $subUnit = SubUnit::factory()->create();
        $admin = $this->manageEmployees(User::factory()->subUnitAdmin($subUnit)->create(), $this->ani);
        $others = FingerprintConversion::factory()->create();
        Sanctum::actingAs($admin);

        $id = $this->uploadFingerprint([
            ['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => ['2026-10-02' => ['07:00']]],
            ['machine_id' => '076267', 'machine_name' => 'BUDI SANTOSO', 'scans' => ['2026-10-02' => ['07:00']]],
        ], extra: ['sub_unit_id' => SubUnit::factory()->create()->id])->assertCreated()->assertJsonPath('data.sub_unit.id', $subUnit->id)->json('data.id');

        $rows = collect($this->getJson("/api/v1/fingerprint-conversions/{$id}/matches")->json('data.rows'))->keyBy('machine_id');
        $this->assertSame(['auto_registration', 'skipped_out_of_scope'], [$rows['1218']['result'], $rows['076267']['result']]);
        $this->assertNull($rows['076267']['employee']);

        $this->getJson("/api/v1/fingerprint-conversions/{$others->id}")->assertForbidden();
        $this->getJson('/api/v1/fingerprint-conversions?period=2026-10&employee_category=casual')->assertJsonCount(1, 'data.items');
    }

    public function test_downloads_original_and_sample_files(): void
    {
        $id = $this->uploadFingerprint([['machine_id' => '1218']])->json('data.id');

        $this->get("/api/v1/fingerprint-conversions/{$id}/original-file")
            ->assertOk()
            ->assertDownload('Daftar Catatan.xlsx');
        $this->get('/api/v1/fingerprint-conversions/sample-file')
            ->assertOk()
            ->assertDownload('Contoh Daftar Catatan Finger Print.xlsx');
    }
}
