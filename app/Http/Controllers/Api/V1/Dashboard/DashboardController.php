<?php

namespace App\Http\Controllers\Api\V1\Dashboard;

use App\Enums\Ability;
use App\Enums\EmploymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\DashboardRequest;
use App\Models\CostCenter;
use App\Models\Division;
use App\Models\PayrollGroup;
use App\Models\PlacementCategory;
use App\Models\PlacementObject;
use App\Models\PositionAssignment;
use App\Models\SubUnit;
use App\Services\Dashboard\DashboardWidgets;
use App\Services\Dashboard\Dimensions;
use App\Services\Dashboard\MobileDashboard;
use App\Support\ApiResponse;
use App\Support\SubUnitAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard HR (Tahap A: ringkasan, komposisi karyawan, upah Casual & DW).
 *
 *   GET /dashboard                  semua widget (periode sama, tanpa filter)
 *   GET /dashboard/widgets/{key}    satu widget, boleh pakai filter & group_by
 *   GET /dashboard/filter-options   pilihan filter
 *
 * Periode: from & to (YYYY-MM-DD), bulan utuh; bawaan 1 Januari tahun berjalan s.d. hari ini.
 * Service dashboard menyimpan hasil hitungan selama satu permintaan, jadi diterima per method (bukan lewat constructor,
 * karena instance controller bisa dipakai ulang oleh router untuk permintaan berikutnya).
 */
class DashboardController extends Controller
{
    /**
     * Semua widget dashboard
     */
    public function index(DashboardRequest $request, DashboardWidgets $widgets, MobileDashboard $mobile): JsonResponse
    {
        $period = $request->period();

        return ApiResponse::success([
            'from' => $period->from->toDateString(),
            'to' => $period->to->toDateString(),
            'period_label' => $period->label(),
            'widgets' => array_values($widgets->all($period)),
            /** Aplikasi mobile, bulan berjalan (lihat App\Services\Dashboard\MobileDashboard). */
            'mobile' => $mobile->summary($request->user()),
        ], 'Dashboard.');
    }

    /**
     * Ringkasan aplikasi mobile
     *
     * Bulan berjalan, ikut cakupan sub unit. pending_verifications null tanpa pengajuan.verifikasi; mood_distribution
     * null tanpa mood.lihat. Boleh dibuka pemilik absen-bertanda.tinjau atau akun-mobile.lihat.
     */
    public function mobileSummary(Request $request, MobileDashboard $mobile): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasAbility(Ability::FlaggedAttendanceReview) && ! $user->hasAbility(Ability::MobileAccountView)) {
            SubUnitAccess::deny();
        }

        return ApiResponse::success($mobile->summary($user), 'Ringkasan aplikasi mobile.');
    }

    /**
     * Satu widget dashboard
     */
    public function widget(DashboardRequest $request, DashboardWidgets $widgets, string $key): JsonResponse
    {
        if (! DashboardWidgets::exists($key)) {
            return ApiResponse::error('Widget tidak ditemukan.', 404);
        }

        $groupBy = $request->input('group_by');
        $choices = DashboardWidgets::GROUP_BY[$key] ?? [];
        if ($groupBy !== null && ! in_array($groupBy, $choices, true)) {
            throw ValidationException::withMessages(['group_by' => $choices === []
                ? 'Widget ini tidak memakai group_by'
                : 'group_by hanya boleh: '.implode(', ', $choices)]);
        }

        $widget = $widgets->one($key, $request->period(), $request->filters(), $groupBy);

        return ApiResponse::success($widget, 'Widget dashboard.');
    }

    /**
     * Pilihan filter dashboard & analitik
     *
     * Admin Sub Unit: pilihan sub unit = sub unitnya sendiri + sub unit jabatan berjalan karyawan yang dikelola.
     */
    public function filterOptions(SubUnitAccess $access): JsonResponse
    {
        return ApiResponse::success([
            'sub_units' => SubUnit::query()
                ->when($access->isLimited(), fn ($query) => $query->where(fn ($inner) => $inner
                    ->whereKey($access->subUnitId)
                    ->orWhereIn('id', $access->scopeEmployeeColumn(
                        PositionAssignment::query()->active()->select('sub_unit_id'),
                        'employee_id',
                    ))))
                ->orderBy('name')
                ->get(['id', 'name']),
            'divisions' => Division::query()->orderBy('name')->get(['id', 'name']),
            'segments' => PlacementCategory::query()->orderBy('name')->get(['id', 'name']),
            'placement_objects' => PlacementObject::query()->orderBy('name')->get(['id', 'name', 'category_id'])
                ->map(fn (PlacementObject $object) => ['id' => $object->id, 'name' => $object->name, 'segment_id' => $object->category_id]),
            'cost_centers' => CostCenter::query()->orderBy('code')->get(['id', 'code', 'name']),
            'payroll_groups' => PayrollGroup::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'employment_statuses' => array_map(
                fn (EmploymentStatus $status) => ['id' => $status->value, 'name' => Dimensions::statusLabel($status->value)],
                EmploymentStatus::cases(),
            ),
        ], 'Pilihan filter dashboard.');
    }
}
