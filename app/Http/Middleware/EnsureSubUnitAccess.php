<?php

namespace App\Http\Middleware;

use App\Models\Employee;
use App\Models\PositionAssignment;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\WorkGroup;
use App\Support\SubUnitAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware "sub-unit": menolak (403) Admin Sub Unit yang membuka data di luar sub unitnya lewat alamat,
 * mis. GET /employees/{id} karyawan sub unit lain. Diperiksa dari model di parameter route:
 *
 *   {employee}            karyawan terlihat (?period kalau dikirim, selain itu hari ini) — lihat SubUnitAccess
 *   {positionAssignment}  karyawan pemilik penugasan terlihat
 *   {work_group}          regu milik sub unitnya
 *   {schedule_period}     jadwal milik sub unitnya (schedule_periods.sub_unit_id)
 *   {schedule}            sel jadwal dari jadwal milik sub unitnya
 *
 * Daftar (index) disaring di controller/service masing-masing, bukan di sini.
 */
class EnsureSubUnitAccess
{
    public function __construct(private SubUnitAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->access->isLimited()) {
            $period = is_string($request->query('period')) ? $request->query('period') : null;

            foreach ($request->route()?->parameters() ?? [] as $model) {
                match (true) {
                    $model instanceof Employee => $this->access->ensureEmployee($model, $period),
                    $model instanceof PositionAssignment => $this->access->ensureEmployee($model->employee, $period),
                    $model instanceof WorkGroup => $this->access->ensureSubUnit($model->sub_unit_id),
                    $model instanceof SchedulePeriod => $this->access->ensureSubUnit($model->sub_unit_id),
                    $model instanceof Schedule => $this->access->ensureSubUnit($model->period->sub_unit_id),
                    default => null,
                };
            }
        }

        return $next($request);
    }
}
