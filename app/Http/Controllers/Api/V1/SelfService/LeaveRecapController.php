<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Enums\SelfServiceType;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Services\Mobile\EmployeeContext;
use App\Services\SelfService\LeaveStats;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * REKAP IZIN & CUTI (Bagian F5, pengganti "Saldo Cuti"; layanan-mandiri.atur). Akumulasi per karyawan per tahun,
 * BUKAN saldo.
 *
 *   GET /leave-recap?year=&search=&sub_unit_id=&employment_status=&page=&per_page=
 *     item: { employee: {id, name, nik, registration_number, employment_status, position_title, sub_unit_name},
 *             totals: {leave_days, permit_days, permit_hours}, by_type: [{leave_type_id, name, days, hours}], pending_days }
 *
 * Karyawan yang tampil: status kepegawaian di Aturan Pengajuan yang aktif, ditambah siapa pun yang punya pengajuan tahun itu.
 */
class LeaveRecapController extends Controller
{
    public function __invoke(Request $request, LeaveStats $stats, EmployeeContext $context): JsonResponse
    {
        $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sub_unit_id' => ['nullable', 'string'],
            'employment_status' => ['nullable', Rule::in(EmploymentStatus::values())],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);
        $year = (int) ($request->input('year') ?? LocalTime::today()->year);
        $search = trim((string) $request->input('search'));
        $today = LocalTime::today()->toDateString();

        $query = Employee::query()
            ->with(['assignments.position', 'assignments.subUnit'])
            ->where(fn (Builder $visible) => $visible
                ->where(fn (Builder $eligible) => $eligible
                    ->where('active_status', EmployeeActiveStatus::Active->value)
                    ->whereIn('employment_status', SelfServiceSetting::current()->eligible_employment_statuses ?? []))
                ->orWhereIn('id', SelfServiceRequest::query()
                    ->whereIn('type', [SelfServiceType::Permit->value, SelfServiceType::Leave->value])
                    ->whereDateBetween('start_date', "{$year}-01-01", "{$year}-12-31")
                    ->select('employee_id')))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhere('nik', 'like', "%{$search}%")
                ->orWhere('registration_number', 'like', "%{$search}%")))
            ->when($request->input('employment_status'), fn (Builder $query, string $status) => $query->where('employment_status', $status))
            ->when($request->input('sub_unit_id'), fn (Builder $query, string $subUnitId) => $query->whereHas('assignments', fn (Builder $assignments) => $assignments
                ->where('sub_unit_id', $subUnitId)
                ->whereDate('start_date', '<=', $today)
                ->where(fn (Builder $end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $today))))
            ->orderBy('name')
            ->orderBy('id');

        $page = Paginated::of($query, $request->input('per_page'), $request->input('page'), fn (Employee $employee) => $employee);
        $accumulation = $stats->accumulation(array_map(fn (Employee $employee) => $employee->id, $page['items']), $year);
        $page['items'] = array_map(function (Employee $employee) use ($accumulation, $context) {
            $main = $context->mainAssignment($employee);
            $row = $accumulation[$employee->id];

            return [
                'employee' => [
                    'id' => $employee->id,
                    'name' => $employee->name,
                    'nik' => $employee->nik,
                    'registration_number' => $employee->registration_number,
                    'employment_status' => $employee->employment_status,
                    'position_title' => $main?->position?->title,
                    'sub_unit_name' => $main?->subUnit?->name,
                ],
                'totals' => ['leave_days' => $row['leave_days'], 'permit_days' => $row['permit_days'], 'permit_hours' => $row['permit_hours']],
                'by_type' => $row['by_type'],
                'pending_days' => $row['pending_days'],
            ];
        }, $page['items']);
        $page['meta']['year'] = $year;

        return ApiResponse::success($page, 'Rekap izin & cuti.');
    }
}
