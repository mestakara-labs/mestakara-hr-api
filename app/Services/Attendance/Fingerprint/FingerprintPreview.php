<?php

namespace App\Services\Attendance\Fingerprint;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Models\AttendanceDay;
use App\Models\FingerprintConversion;
use App\Models\FingerprintConversionSetting;
use App\Models\Schedule;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\PeriodEmployee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * PRATINJAU konversi (dihitung ulang setiap dibuka, tidak disimpan) = apa yang akan ditulis saat diterapkan.
 * Hanya karyawan TERCOCOKKAN (FingerprintMatcher). Kolom = SELURUH tanggal periode; hanya tanggal DI DALAM rentang file
 * yang diproses. File sebagian bulan (mis. 1–27 Nov) tetap bisa dikonversi: tanggal di luar rentang file
 * (flag outside_file) tidak ditulis saat diterapkan — tampil kosong, atau isi tersimpan dari sumber lain apa adanya —
 * dan tidak ikut total / ringkasan.
 *
 * 1. Shift malam (pengaturan night_shift_carry_over aktif): scan s di tanggal d dipindah ke d-1 bila
 *      a. Jadwal Kerja d-1 memakai shift lintas tengah malam (beberapa baris: planned_end paling akhir),
 *      b. s <= planned_end(d-1) + checkout_window_after_minutes (jendela absen pulang, sama dengan ShiftWindow mobile),
 *      c. s < planned_start(d) - checkin_window_before_minutes (beberapa baris: jendela masuk paling awal;
 *         d libur / tanpa jadwal = terpenuhi).
 *    d-1 di luar rentang file -> scan dibuang (dropped_scans). Scan <= 06:00 yang tidak dipindah karena d-1 tanpa
 *    shift malam -> tanda night_scan_no_schedule (tetap K).
 *    Jadwal = semua jadwal tersimpan (Draf, Terbit, Terkunci), sama dengan mobile.
 * 2. Ada scan (sendiri / pindahan) -> K.
 * 3. Tanpa scan, berurutan:
 *      a. hari bersumber import_excel berkode selain K (I, S, C, DW, L, M) -> dibiarkan;
 *      b. Jadwal Kerja hari itu libur (SEMUA barisnya tanpa shift) -> L;
 *      c. selain itu -> kosong (hari import_excel K / finger_print dikosongkan).
 * 4. Hari bersumber mobile / atasan / pengajuan / manual (data terakhir berlaku, 1 Des 2026):
 *      - ada scan & kode lain -> DIGANTI K (flag conflict, sumber finger_print); isi lama jadi referensi;
 *      - ada scan & sudah K, atau tanpa scan -> dibiarkan (mesin tidak punya data lain hari itu);
 *      - flag from_mobile = sudah K dari mobile / atasan (dibiarkan).
 * 5. Tanggal karyawan tidak aktif: tidak disentuh.
 */
class FingerprintPreview
{
    /** Batas jam scan dini hari untuk peringatan night_scan_no_schedule. */
    private const EARLY_SCAN_UNTIL = '06:00';

    public const FLAG_CONFLICT = 'conflict';

    public const FLAG_FROM_MOBILE = 'from_mobile';

    public const FLAG_CARRIED_OVER = 'carried_over';

    public const FLAG_NIGHT_SCAN_NO_SCHEDULE = 'night_scan_no_schedule';

    /** Tanggal periode di luar rentang file: tidak diproses & tidak ditulis. */
    public const FLAG_OUTSIDE_FILE = 'outside_file';

    public function __construct(private FingerprintMatcher $matcher) {}

    /**
     * @param  bool|null  $carryOver  null = pengaturan saat ini
     */
    public function build(FingerprintConversion $conversion, ?FingerprintMatchResult $match = null, ?bool $carryOver = null): FingerprintPreviewResult
    {
        $match ??= $this->matcher->match($conversion);
        $carryOver ??= FingerprintConversionSetting::current()->night_shift_carry_over;
        $start = $conversion->file_period_start->copy()->startOfDay();
        $end = $conversion->file_period_end->copy()->startOfDay();
        $dates = [];
        for ($date = $start->copy(); $date->lessThanOrEqualTo($end); $date->addDay()) {
            $dates[] = $date->toDateString();
        }
        $period = new AttendancePeriod($conversion->period);
        $periodDates = array_values(array_unique([...$period->dates(), ...$dates]));
        sort($periodDates);
        $inFile = array_flip($dates);

        $employeeIds = array_keys($match->matched);
        $schedules = $this->schedules($employeeIds, $start->copy()->subDay(), $end);
        $existing = $this->existingDays($employeeIds, Carbon::parse($periodDates[0]), Carbon::parse(end($periodDates)));
        $periodKs = $this->periodKCounts($employeeIds, $period, $start, $end);

        $rows = [];
        $writes = [];
        $totals = ['carried_over_scans' => 0, 'dropped_scans' => 0];
        foreach ($match->matched as $employeeId => $entry) {
            [$own, $carried, $dropped, $earlyWithoutSchedule] = $this->shiftScans($entry['scans'], $schedules[$employeeId] ?? [], $dates, $carryOver);
            $totals['carried_over_scans'] += array_sum(array_map('count', $carried));
            $totals['dropped_scans'] += $dropped;

            $cells = [];
            foreach ($periodDates as $date) {
                if (! isset($inFile[$date])) {
                    $cells[] = $this->outsideFileCell($date, $existing[$employeeId][$date] ?? null);

                    continue;
                }

                [$cell, $write] = $this->cell(
                    $entry['employee'],
                    $date,
                    $own[$date] ?? [],
                    $carried[$date] ?? [],
                    isset($earlyWithoutSchedule[$date]),
                    $existing[$employeeId][$date] ?? null,
                    $schedules[$employeeId][$date] ?? [],
                );
                $cells[] = $cell;
                if ($write !== null) {
                    $writes[] = ['employee_id' => $employeeId, 'date' => $date, 'values' => $write === false ? null : ['status_code' => $write]];
                }
            }

            $rows[$employeeId] = $this->row($entry, $cells, $periodKs[$employeeId] ?? 0, $match->rows);
        }

        return new FingerprintPreviewResult($periodDates, $rows, $this->summary($rows, $match, $totals), $writes, ['night_shift_carry_over' => $carryOver]);
    }

    /**
     * Geser scan pulang shift malam ke hari sebelumnya.
     *
     * @param  array<string, list<string>>  $scans
     * @param  array<string, list<Schedule>>  $schedules  per tanggal
     * @param  list<string>  $dates
     *                               Hasil: [scan sendiri per tanggal, scan pindahan per tanggal tujuan (d-1), jumlah scan dibuang,
     *                               tanggal yang punya scan dini hari tanpa shift malam d-1].
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>, 2: int, 3: array<string, true>}
     */
    private function shiftScans(array $scans, array $schedules, array $dates, bool $carryOver): array
    {
        if (! $carryOver) {
            return [$scans, [], 0, []];
        }

        $inRange = array_flip($dates);
        $own = [];
        $carried = [];
        $dropped = 0;
        $early = [];
        foreach ($scans as $date => $times) {
            $previous = Carbon::parse($date)->subDay()->toDateString();
            $night = $this->nightShift($schedules[$previous] ?? []);
            $checkInOpens = $this->earliestCheckIn($schedules[$date] ?? []);

            foreach ($times as $time) {
                $at = Carbon::parse($date.' '.$time);
                $moves = $night !== null
                    && $at->lessThanOrEqualTo($night->planned_end->copy()->addMinutes($night->shift->checkout_window_after_minutes))
                    && ($checkInOpens === null || $at->lessThan($checkInOpens));

                if (! $moves) {
                    $own[$date][] = $time;
                    if ($night === null && $time <= self::EARLY_SCAN_UNTIL) {
                        $early[$date] = true;
                    }

                    continue;
                }
                if (isset($inRange[$previous])) {
                    $carried[$previous][] = $time;
                } else {
                    $dropped++;
                }
            }
        }

        return [$own, $carried, $dropped, $early];
    }

    /** Baris jadwal lintas tengah malam dengan planned_end paling akhir, atau null. */
    private function nightShift(array $schedules): ?Schedule
    {
        return collect($schedules)
            ->filter(fn (Schedule $schedule) => $schedule->shift !== null && $schedule->planned_end !== null
                && $schedule->planned_end->toDateString() > $schedule->work_date->toDateString())
            ->sortByDesc(fn (Schedule $schedule) => $schedule->planned_end->timestamp)
            ->first();
    }

    /** Waktu jendela absen masuk paling awal dibuka pada tanggal itu, atau null (libur / tanpa jadwal). */
    private function earliestCheckIn(array $schedules): ?Carbon
    {
        return collect($schedules)
            ->filter(fn (Schedule $schedule) => $schedule->shift !== null && $schedule->planned_start !== null)
            ->map(fn (Schedule $schedule) => $schedule->planned_start->copy()->subMinutes($schedule->shift->checkin_window_before_minutes))
            ->sortBy(fn (Carbon $at) => $at->timestamp)
            ->first();
    }

    /**
     * Sel tanggal periode di luar rentang file: isi tersimpan apa adanya (biasanya kosong), tidak ditulis.
     *
     * @return array<string, mixed>
     */
    private function outsideFileCell(string $date, ?AttendanceDay $day): array
    {
        return [
            'date' => $date, 'code' => $day?->status_code->value, 'flag' => self::FLAG_OUTSIDE_FILE,
            'scans' => [], 'carried_scans' => [], 'source' => $day?->source->value,
        ];
    }

    /**
     * Satu sel pratinjau + penulisan saat diterapkan (null = tidak ditulis, false = kosongkan, string = kode).
     *
     * @param  list<string>  $own
     * @param  list<string>  $carried
     * @param  list<Schedule>  $schedules
     * @return array{0: array<string, mixed>, 1: string|false|null}
     */
    private function cell(PeriodEmployee $employee, string $date, array $own, array $carried, bool $earlyWithoutSchedule, ?AttendanceDay $day, array $schedules): array
    {
        $existingCode = $day?->status_code->value;
        $cell = ['date' => $date, 'code' => $existingCode, 'flag' => null, 'scans' => $own, 'carried_scans' => $carried, 'source' => $day?->source->value];

        // Tanggal karyawan tidak aktif: tidak disentuh.
        if (! $employee->isActiveOn($date)) {
            return [$cell, null];
        }

        $hasScan = $own !== [] || $carried !== [];
        $keepsExcel = ! $hasScan && $day?->source === AttendanceSource::ImportExcel && $day->status_code !== AttendanceCode::Work;
        $desired = match (true) {
            $hasScan => AttendanceCode::Work->value,
            $keepsExcel => $existingCode,
            $schedules !== [] && collect($schedules)->every(fn (Schedule $schedule) => $schedule->shift_id === null) => AttendanceCode::DayOff->value,
            default => null,
        };

        // Mobile / atasan / pengajuan / manual: hanya scan yang mengganti (menjadi K); tanpa scan dibiarkan.
        if ($day !== null && in_array($day->source, [AttendanceSource::Mobile, AttendanceSource::Supervisor, AttendanceSource::Manual], true)) {
            if (! $hasScan || $existingCode === AttendanceCode::Work->value) {
                $fromMobile = $existingCode === AttendanceCode::Work->value
                    && in_array($day->source, [AttendanceSource::Mobile, AttendanceSource::Supervisor], true);
                $cell['flag'] = $fromMobile ? self::FLAG_FROM_MOBILE : null;

                return [$cell, null];
            }

            return [[...$cell, 'code' => AttendanceCode::Work->value, 'source' => AttendanceSource::FingerPrint->value, 'flag' => self::FLAG_CONFLICT], AttendanceCode::Work->value];
        }

        if ($keepsExcel) {
            return [$cell, null];
        }

        if ($desired === null) {
            return [[...$cell, 'code' => null, 'source' => null], $day === null ? null : false];
        }

        $cell = [...$cell, 'code' => $desired, 'source' => AttendanceSource::FingerPrint->value];
        $cell['flag'] = match (true) {
            $desired === AttendanceCode::Work->value && $earlyWithoutSchedule => self::FLAG_NIGHT_SCAN_NO_SCHEDULE,
            $carried !== [] => self::FLAG_CARRIED_OVER,
            default => null,
        };

        return [$cell, $desired];
    }

    /**
     * @param  array{employee: PeriodEmployee, machine_ids: list<string>}  $entry
     * @param  list<array<string, mixed>>  $cells
     * @param  list<array{machine_id: string, result: string}>  $matchRows
     * @return array<string, mixed>
     */
    private function row(array $entry, array $cells, int $kOutsideFile, array $matchRows): array
    {
        $periodEmployee = $entry['employee'];
        $codes = array_count_values(array_filter(array_column(self::fileCells($cells), 'code')));
        $costCenter = $periodEmployee->costCenter?->costCenter;
        $results = array_column($matchRows, 'result', 'machine_id');
        $k = $codes[AttendanceCode::Work->value] ?? 0;
        $cap = $periodEmployee->capDays();

        return [
            'employee' => [
                ...$this->matcher->employeeSummary($periodEmployee->employee, $periodEmployee),
                'cost_center_code' => $costCenter?->code,
                'cost_center_description' => $costCenter?->name,
            ],
            'machine_id' => $entry['machine_ids'][0],
            'cells' => $cells,
            'totals' => [
                'k' => $k,
                'l' => $codes[AttendanceCode::DayOff->value] ?? 0,
                'i_s' => ($codes[AttendanceCode::Permission->value] ?? 0) + ($codes[AttendanceCode::Sick->value] ?? 0),
            ],
            // Internal (tidak dikirim): kebutuhan ringkasan & saringan.
            '_matched_by' => in_array(FingerprintMatcher::SAVED_MAPPING, array_map(fn (string $id) => $results[$id] ?? null, $entry['machine_ids']), true)
                ? FingerprintMatcher::SAVED_MAPPING : FingerprintMatcher::AUTO_REGISTRATION,
            '_over_limit' => $cap !== null && $k + $kOutsideFile > $cap,
            '_sub_unit_id' => $periodEmployee->subUnit()['id'] ?? null,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array{carried_over_scans: int, dropped_scans: int}  $totals
     * @return array<string, int>
     */
    private function summary(array $rows, FingerprintMatchResult $match, array $totals): array
    {
        $cells = collect($rows)->flatMap(fn (array $row) => self::fileCells($row['cells']));
        $flags = $cells->countBy(fn (array $cell) => $cell['flag'] ?? '');

        return [
            'employees_filled' => collect($rows)->filter(fn (array $row) => $row['totals']['k'] > 0)->count(),
            'auto_count' => collect($rows)->where('_matched_by', FingerprintMatcher::AUTO_REGISTRATION)->count(),
            'confirmed_count' => collect($rows)->where('_matched_by', FingerprintMatcher::SAVED_MAPPING)->count(),
            'without_fingerprint' => $match->inScope->count() - count($rows),
            'k_days' => $cells->where('code', AttendanceCode::Work->value)->count(),
            'carried_over_scans' => $totals['carried_over_scans'],
            'dropped_scans' => $totals['dropped_scans'],
            'conflict_count' => $flags[self::FLAG_CONFLICT] ?? 0,
            'k_over_limit' => collect($rows)->where('_over_limit', true)->count(),
            'l_days_from_schedule' => $cells->filter(fn (array $cell) => $cell['code'] === AttendanceCode::DayOff->value
                && $cell['source'] === AttendanceSource::FingerPrint->value)->count(),
            'night_scan_no_schedule' => $flags[self::FLAG_NIGHT_SCAN_NO_SCHEDULE] ?? 0,
        ];
    }

    /**
     * Jadwal tersimpan (semua status) per karyawan per tanggal, beserta shift.
     *
     * @param  list<string>  $employeeIds
     * @return array<string, array<string, list<Schedule>>>
     */
    private function schedules(array $employeeIds, Carbon $from, Carbon $to): array
    {
        $byEmployee = [];
        foreach (array_chunk($employeeIds, 500) as $chunk) {
            Schedule::query()
                ->with('shift')
                ->whereIn('employee_id', $chunk)
                ->where('work_date', '>=', $from->toDateString())
                ->where('work_date', '<', $to->copy()->addDay()->toDateString())
                ->get()
                ->each(function (Schedule $schedule) use (&$byEmployee) {
                    $byEmployee[$schedule->employee_id][$schedule->work_date->toDateString()][] = $schedule;
                });
        }

        return $byEmployee;
    }

    /**
     * @param  list<string>  $employeeIds
     * @return array<string, array<string, AttendanceDay>>
     */
    private function existingDays(array $employeeIds, Carbon $from, Carbon $to): array
    {
        $days = [];
        foreach (array_chunk($employeeIds, 500) as $chunk) {
            AttendanceDay::query()
                ->whereIn('employee_id', $chunk)
                ->where('date', '>=', $from->toDateString())
                ->where('date', '<', $to->copy()->addDay()->toDateString())
                ->get()
                ->each(function (AttendanceDay $day) use (&$days) {
                    $days[$day->employee_id][$day->date->toDateString()] = $day;
                });
        }

        return $days;
    }

    /**
     * Hari K tersimpan di periode itu DI LUAR rentang file (untuk peringatan batas hari Casual).
     *
     * @param  list<string>  $employeeIds
     * @return array<string, int>
     */
    private function periodKCounts(array $employeeIds, AttendancePeriod $period, Carbon $from, Carbon $to): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return AttendanceDay::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status_code', AttendanceCode::Work)
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->copy()->addDay()->toDateString())
            // Rentang dengan batas "<" hari berikutnya: kolom date bisa tersimpan berikut jamnya.
            ->where(fn ($query) => $query->where('date', '<', $from->toDateString())->orWhere('date', '>=', $to->copy()->addDay()->toDateString()))
            ->selectRaw('employee_id, count(*) as total')
            ->groupBy('employee_id')
            ->pluck('total', 'employee_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Saring & halaman baris pratinjau untuk respons.
     *
     * @param  array{search?: ?string, sub_unit_id?: ?string, flag?: ?string}  $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function page(FingerprintPreviewResult $preview, array $filters, int $page, int $perPage): array
    {
        $rows = collect($preview->rows)->values();

        if (filled($filters['search'] ?? null)) {
            $needle = mb_strtolower(trim($filters['search']));
            $rows = $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['employee']['name'].' '.$row['employee']['registration_number'].' '.$row['machine_id']), $needle));
        }
        if (filled($filters['sub_unit_id'] ?? null)) {
            $rows = $rows->where('_sub_unit_id', $filters['sub_unit_id']);
        }
        if (filled($filters['flag'] ?? null)) {
            $rows = $rows->filter(fn (array $row) => collect($row['cells'])->contains('flag', $filters['flag']));
        }

        $rows = $rows->sortBy(fn (array $row) => mb_strtolower($row['employee']['name']))->values();

        return [
            'rows' => $rows->forPage($page, $perPage)
                ->map(fn (array $row) => array_filter($row, fn (string $key) => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY))
                ->values()
                ->all(),
            'total' => $rows->count(),
        ];
    }

    /**
     * Sel di dalam rentang file saja (tanpa outside_file).
     *
     * @param  list<array<string, mixed>>  $cells
     * @return list<array<string, mixed>>
     */
    public static function fileCells(array $cells): array
    {
        return array_values(array_filter($cells, fn (array $cell) => $cell['flag'] !== self::FLAG_OUTSIDE_FILE));
    }

    /** @return Collection<int, string> nilai flag yang bisa dipakai menyaring pratinjau */
    public static function flags(): Collection
    {
        return collect([self::FLAG_CONFLICT, self::FLAG_FROM_MOBILE, self::FLAG_CARRIED_OVER, self::FLAG_NIGHT_SCAN_NO_SCHEDULE]);
    }
}
