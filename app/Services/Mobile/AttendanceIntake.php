<?php

namespace App\Services\Mobile;

use App\Enums\AttendanceEventType;
use App\Enums\AttendanceFlag;
use App\Enums\AttendanceMode;
use App\Enums\AttendanceReviewStatus;
use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Enums\Mood;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\Schedule;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\WellbeingNote;
use App\Support\LocalTime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * PENERIMAAN ABSEN MOBILE (Bagian C, PRD 4.3–4.7, 5, 8.3). Satu absen diproses dalam satu transaksi, berurutan
 * menurut waktu kejadian. Jawaban per absen: accepted / rejected + kode.
 *
 *   1. id (UUID dari HP) sudah ada         → jawaban yang sama (kiriman ulang), tanpa data baru
 *   2. isian tidak lengkap                 → rejected invalid
 *   3. HP di-root / lokasi palsu / emulator → rejected integrity_failed (mode developer saja tidak memblokir)
 *   4. waktu: online = waktu server, offline = jam HP (penanda offline)
 *   5. cocokkan jadwal & jendela shift      → rejected no_schedule / outside_window
 *   6. absen oleh atasan: pencatat harus atasan (seluruh keturunan) pada TANGGAL KEJADIAN, bawahan Casual aktif
 *                                           → rejected not_subordinate
 *   7. periode upah tanggal itu dikunci     → rejected period_locked, TETAP DISIMPAN bertanda (arahkan koreksi manual)
 *   8. anti-ganda: satu masuk & satu pulang per karyawan per hari kerja → rejected already_recorded
 *   9. cek area (hanya absen sendiri mode Lokasi Kerja): (jarak − akurasi) ≤ radius salah satu lokasi regu
 *  10. simpan absen + tanda + mood + curhat, lalu hitung ulang attendance_days (DailyRecap)
 */
class AttendanceIntake
{
    /** Absen offline dengan jam HP lebih dari ini setelah waktu server ditolak (jam HP salah / tanpa zona). */
    public const FUTURE_TOLERANCE_MINUTES = 5;

    public const INTEGRITY_MESSAGES = [
        'rooted' => 'HP Anda terdeteksi di-root, tidak dapat melakukan absen.',
        'mocked_location' => 'Lokasi palsu terdeteksi. Matikan aplikasi pemalsu lokasi, lalu coba lagi.',
        'emulator' => 'Absen tidak dapat dilakukan dari emulator.',
    ];

    public function __construct(
        private ShiftWindow $shiftWindow,
        private AreaCheck $area,
        private DailyRecap $recap,
        private SupervisorTree $tree,
        private MobileCapabilities $capabilities,
        private EmployeeContext $context,
    ) {}

    /**
     * Absen untuk diri sendiri (POST /mobile/attendance-events).
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    public function receiveSelf(User $user, ?UserDevice $device, array $events): array
    {
        $employee = $user->employee;
        $canClockSelf = $this->capabilities->of($employee)['clock_self'];

        return $this->each($events, function (array $input) use ($user, $device, $employee, $canClockSelf) {
            if (! $canClockSelf) {
                return $this->rejected($input['id'], 'not_allowed', 'Akun ini tidak dapat absen untuk diri sendiri.');
            }

            return $this->receive($input, $employee, $user, $device, false);
        }, self::selfRules());
    }

    /**
     * Absen oleh atasan untuk bawahan (POST /mobile/subordinate-attendance-events). Mood & curhat diabaikan.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    public function receiveForSubordinates(User $supervisor, ?UserDevice $device, array $events): array
    {
        return $this->each($events, function (array $input) use ($supervisor, $device) {
            $employee = Employee::query()->find($input['employee_id']);
            if ($employee === null) {
                return $this->withEmployee($this->rejected($input['id'], 'not_subordinate', 'Karyawan tidak ditemukan.'), $input['employee_id']);
            }

            return $this->withEmployee($this->receive($input, $employee, $supervisor, $device, true), $employee->id);
        }, self::proxyRules());
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @param  callable(array<string, mixed>): array<string, mixed>  $handler
     * @return list<array<string, mixed>>
     */
    private function each(array $events, callable $handler, array $rules): array
    {
        // Urut menurut waktu kejadian di HP (SYNC-03); jawaban dikembalikan dalam urutan kiriman.
        $order = array_keys($events);
        usort($order, fn ($a, $b) => strcmp((string) ($events[$a]['device_time'] ?? ''), (string) ($events[$b]['device_time'] ?? '')));

        $results = [];
        foreach ($order as $index) {
            $input = is_array($events[$index]) ? $events[$index] : [];
            $validator = Validator::make($input, $rules);
            if ($validator->fails()) {
                $result = $this->rejected((string) ($input['id'] ?? ''), 'invalid', (string) $validator->errors()->first());
                if (array_key_exists('employee_id', $rules)) {
                    $result = $this->withEmployee($result, (string) ($input['employee_id'] ?? ''));
                }
                $results[$index] = $result;

                continue;
            }
            $results[$index] = $handler($validator->validated());
        }
        ksort($results);

        return array_values($results);
    }

    /** @param  array<string, mixed>  $input */
    private function receive(array $input, Employee $employee, User $actor, ?UserDevice $device, bool $bySupervisor): array
    {
        $existing = AttendanceEvent::query()->find($input['id']);
        if ($existing !== null) {
            return $existing->employee_id === $employee->id
                ? $this->resultOf($existing)
                : $this->rejected($input['id'], 'invalid', 'id absen sudah dipakai absen lain.');
        }

        foreach (self::INTEGRITY_MESSAGES as $flag => $message) {
            if (($input['integrity'][$flag] ?? false) === true) {
                return $this->rejected($input['id'], 'integrity_failed', $message);
            }
        }

        $type = AttendanceEventType::from($input['event_type']);
        $isOffline = (bool) ($input['is_offline'] ?? false);
        $occurredAt = $isOffline ? LocalTime::fromIso($input['device_time']) : LocalTime::now();
        if ($isOffline && $occurredAt->greaterThan(LocalTime::now()->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
            return $this->rejected($input['id'], 'invalid', 'Waktu absen di HP lebih maju dari waktu server. Periksa jam HP.');
        }
        $mode = AttendanceMode::from($input['attendance_mode'] ?? AttendanceMode::Regular->value);
        if ($bySupervisor) {
            $mode = AttendanceMode::Regular;
        }

        if ($bySupervisor && ! $this->maySupervise($actor, $employee, $occurredAt->toDateString())) {
            return $this->rejected($input['id'], 'not_subordinate', "{$employee->name} bukan bawahan Casual Anda pada tanggal itu.");
        }

        $match = $this->shiftWindow->match($employee->id, $type, $occurredAt);
        if ($match['code'] !== null) {
            return $this->rejected($input['id'], $match['code'], $match['code'] === 'no_schedule'
                ? 'Tidak ada jadwal kerja pada tanggal ini.'
                : 'Di luar jendela absen '.($type === AttendanceEventType::ClockIn ? 'masuk' : 'pulang').' shift.');
        }
        /** @var Schedule $schedule */
        $schedule = $match['schedule'];
        $workDate = $schedule->work_date->toDateString();

        // Shift malam: hari kerja = tanggal mulai shift; relasi atasan diperiksa lagi pada tanggal itu.
        if ($bySupervisor && $workDate !== $occurredAt->toDateString() && ! $this->maySupervise($actor, $employee, $workDate)) {
            return $this->rejected($input['id'], 'not_subordinate', "{$employee->name} bukan bawahan Casual Anda pada tanggal itu.");
        }

        try {
            return DB::transaction(function () use ($input, $employee, $actor, $device, $bySupervisor, $type, $isOffline, $occurredAt, $mode, $schedule, $workDate) {
                Employee::query()->whereKey($employee->id)->lockForUpdate()->first();

                if ($this->isLocked($workDate)) {
                    $event = $this->store($input, $employee, $actor, $device, $bySupervisor, $type, $isOffline, $occurredAt, $mode, $schedule, $workDate, [
                        'status' => AttendanceEvent::STATUS_REJECTED, 'reject_code' => 'period_locked', 'is_valid' => false,
                        'invalid_reason' => 'periode dikunci',
                    ]);
                    $this->flag($event, [AttendanceFlag::RejectedPeriodLocked, ...($isOffline ? [AttendanceFlag::Offline] : [])], AttendanceReviewStatus::NeedsCorrection);

                    return $this->resultOf($event);
                }

                $previous = AttendanceEvent::query()
                    ->with('recorder.employee')
                    ->where('employee_id', $employee->id)
                    ->whereDate('work_date', $workDate)
                    ->where('event_type', $type->value)
                    ->where('status', AttendanceEvent::STATUS_ACCEPTED)
                    ->first();
                if ($previous !== null) {
                    return $this->rejected($input['id'], 'already_recorded', $this->alreadyRecordedMessage($previous, $type, $bySupervisor));
                }

                $area = ['location' => null, 'distance_m' => null, 'effective_distance_m' => null, 'inside' => true];
                if (! $bySupervisor && $mode === AttendanceMode::Regular) {
                    $locations = $this->area->locationsOf($employee->id, $workDate);
                    $area = $this->area->check($locations, (float) $input['latitude'], (float) $input['longitude'], (float) ($input['accuracy_m'] ?? 0));
                    $invalidReason = $locations->isEmpty() ? 'regu belum punya lokasi absen' : 'di luar area';
                }

                $event = $this->store($input, $employee, $actor, $device, $bySupervisor, $type, $isOffline, $occurredAt, $mode, $schedule, $workDate, [
                    'status' => AttendanceEvent::STATUS_ACCEPTED,
                    'attendance_location_id' => $area['location']?->id,
                    'distance_m' => $area['distance_m'],
                    'effective_distance_m' => $area['effective_distance_m'],
                    'is_valid' => $area['inside'],
                    'invalid_reason' => $area['inside'] ? null : ($invalidReason ?? 'di luar area'),
                ]);

                $flags = array_values(array_filter([
                    $area['inside'] ? null : AttendanceFlag::OutsideArea,
                    $isOffline ? AttendanceFlag::Offline : null,
                    $bySupervisor ? AttendanceFlag::BySupervisor : null,
                    $mode === AttendanceMode::FieldDuty ? AttendanceFlag::FieldDuty : null,
                ]));
                $this->flag($event, $flags, $mode === AttendanceMode::FieldDuty ? AttendanceReviewStatus::AwaitingSupervisor : AttendanceReviewStatus::Pending);

                if (! $bySupervisor) {
                    $this->storeNote($event, $employee, $input['note'] ?? null);
                }
                if ($mode === AttendanceMode::FieldDuty) {
                    app(FieldDutyRequests::class)->fromEvent($event, $employee);
                }

                $this->recap->recompute($employee->id, $workDate);

                return $this->resultOf($event->refresh());
            });
        } catch (QueryException $exception) {
            // Kiriman ganda bersamaan dengan id yang sama: jawab seperti kiriman ulang.
            $existing = AttendanceEvent::query()->find($input['id']);
            if ($existing === null) {
                throw $exception;
            }

            return $this->resultOf($existing);
        }
    }

    /** @param  array<string, mixed>  $values */
    private function store(
        array $input, Employee $employee, User $actor, ?UserDevice $device, bool $bySupervisor, AttendanceEventType $type,
        bool $isOffline, Carbon $occurredAt, AttendanceMode $mode, Schedule $schedule, string $workDate, array $values,
    ): AttendanceEvent {
        $integrity = array_intersect_key((array) ($input['integrity'] ?? []), array_flip(['rooted', 'emulator', 'mocked_location', 'developer_mode']));

        return AttendanceEvent::query()->create([
            'id' => $input['id'],
            'employee_id' => $employee->id,
            'event_type' => $type,
            'work_date' => $workDate,
            'occurred_at' => $occurredAt,
            'device_time' => LocalTime::fromIso($input['device_time']),
            'time_source' => $isOffline ? 'device' : 'server',
            'is_offline' => $isOffline,
            'received_at' => now(),
            'latitude' => $input['latitude'],
            'longitude' => $input['longitude'],
            'accuracy_m' => isset($input['accuracy_m']) ? (int) round((float) $input['accuracy_m']) : null,
            'device_id' => $input['device_id'] ?? $device?->device_id,
            'user_device_id' => $device?->id,
            'device_name' => $device?->name,
            'integrity' => $integrity,
            'integrity_verdict' => ($integrity['developer_mode'] ?? false) === true ? 'warning' : 'ok',
            'schedule_id' => $schedule->id,
            'recorded_by' => $bySupervisor ? $actor->id : null,
            'mood' => $bySupervisor ? null : ($input['mood'] ?? null),
            'attendance_mode' => $mode,
            'field_duty' => $mode === AttendanceMode::FieldDuty ? array_intersect_key((array) ($input['field_duty'] ?? []), array_flip([
                'destination', 'agenda', 'party', 'estimated_end', 'letter_number', 'attachment_name',
            ])) : null,
            ...$values,
        ]);
    }

    /** @param  list<AttendanceFlag>  $flags */
    private function flag(AttendanceEvent $event, array $flags, AttendanceReviewStatus $status): void
    {
        if ($flags === []) {
            return;
        }

        AttendanceEventReview::query()->create([
            'attendance_event_id' => $event->id,
            'flags' => array_map(fn (AttendanceFlag $flag) => $flag->value, $flags),
            'status' => $status,
        ]);
    }

    /** Simpan curhat (opsional). Curhat anonim TANPA tautan ke absen / karyawan dan tanpa jam terima. */
    private function storeNote(AttendanceEvent $event, Employee $employee, mixed $note): void
    {
        $text = is_array($note) ? trim((string) ($note['text'] ?? '')) : '';
        $tags = is_array($note) ? array_values(array_filter((array) ($note['tags'] ?? []), 'is_string')) : [];
        if ($text === '' && $tags === []) {
            return;
        }

        $anonymous = (bool) ($note['is_anonymous'] ?? false);
        $received = LocalTime::wallClockOf(now());

        WellbeingNote::query()->create([
            'attendance_event_id' => $anonymous ? null : $event->id,
            'employee_id' => $anonymous ? null : $employee->id,
            'sub_unit_id' => $this->context->mainAssignment($employee)?->sub_unit_id,
            'event_type' => $event->event_type->value,
            'mood' => $event->mood,
            'text' => $text === '' ? null : mb_substr($text, 0, 500),
            'tags' => $tags,
            'is_anonymous' => $anonymous,
            'received_date' => $received->toDateString(),
            'received_part_of_day' => WellbeingNote::partOfDay($received->hour),
            'received_at' => $anonymous ? null : now(),
        ]);
    }

    private function maySupervise(User $actor, Employee $employee, string $workDate): bool
    {
        return $actor->employee_id !== null
            && $employee->employment_status === EmploymentStatus::Casual->value
            && $employee->active_status === EmployeeActiveStatus::Active->value
            && $this->tree->isSupervisorOf($actor->employee_id, $employee->id, $workDate);
    }

    private function isLocked(string $workDate): bool
    {
        return PayrollPeriod::query()->where('period', substr($workDate, 0, 7))->where('status', PayrollPeriodStatus::Locked)->exists();
    }

    private function alreadyRecordedMessage(AttendanceEvent $previous, AttendanceEventType $type, bool $bySupervisor): string
    {
        $time = $previous->occurred_at->format('H.i');
        $recorder = $previous->recorder;
        $name = $recorder === null ? null : self::shortName($recorder->employee?->name ?? $recorder->name);

        if ($bySupervisor || $recorder !== null) {
            return $recorder === null
                ? "Sudah absen sendiri pukul {$time}"
                : "Sudah diabsenkan oleh {$name} pukul {$time}";
        }

        return 'Sudah absen '.($type === AttendanceEventType::ClockIn ? 'masuk' : 'pulang')." pukul {$time}";
    }

    /** "Budi Santoso" → "Budi S." */
    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [$name];

        return count($parts) > 1 ? $parts[0].' '.mb_substr($parts[1], 0, 1).'.' : $name;
    }

    /** Jawaban untuk absen yang tersimpan (diterima atau ditolak karena periode dikunci). */
    public function resultOf(AttendanceEvent $event): array
    {
        if ($event->status === AttendanceEvent::STATUS_REJECTED) {
            return $this->rejected($event->id, (string) $event->reject_code, 'Ditolak: periode dikunci. Hubungi Superadmin untuk koreksi manual.');
        }

        $event->loadMissing(['location', 'review']);
        $schedule = $event->schedule_id === null ? null : Schedule::query()->with('shift')->find($event->schedule_id);

        return [
            'id' => $event->id,
            'status' => 'accepted',
            'occurred_at' => LocalTime::iso($event->occurred_at),
            'work_date' => $event->work_date?->toDateString(),
            'is_valid' => $event->is_valid,
            'invalid_reason' => $event->invalid_reason,
            'work_location_name' => $event->isFieldDuty() ? 'Dinas luar' : $event->location?->name,
            'distance_m' => $event->distance_m,
            'attendance_label' => $schedule?->shift === null ? null : ShiftWindow::label($schedule, $event->event_type, $event->occurred_at),
            'needs_approval' => $event->isFieldDuty(),
            'flags' => $event->review?->flags ?? [],
        ];
    }

    /** @return array{id: string, status: string, code: string, message: string} */
    private function rejected(string $id, string $code, string $message): array
    {
        return ['id' => $id, 'status' => 'rejected', 'code' => $code, 'message' => $message];
    }

    /** Jawaban absen oleh atasan: { id, employee_id, status, code?, message? }. */
    private function withEmployee(array $result, string $employeeId): array
    {
        $answer = ['id' => $result['id'], 'employee_id' => $employeeId, 'status' => $result['status']];
        if ($result['status'] === 'rejected') {
            $answer['code'] = $result['code'];
            $answer['message'] = $result['message'];
        } else {
            $answer['occurred_at'] = $result['occurred_at'];
        }

        return $answer;
    }

    /** @return array<string, mixed> */
    private static function selfRules(): array
    {
        return [
            ...self::commonRules(),
            'mood' => ['nullable', Rule::in(Mood::values())],
            'note' => ['nullable', 'array'],
            'note.text' => ['nullable', 'string', 'max:500'],
            'note.tags' => ['nullable', 'array', 'max:10'],
            'note.tags.*' => ['string', 'max:60'],
            'note.is_anonymous' => ['nullable', 'boolean'],
            'attendance_mode' => ['nullable', Rule::in(AttendanceMode::values())],
            'field_duty' => ['nullable', 'array', 'required_if:attendance_mode,field_duty'],
            'field_duty.destination' => ['required_with:field_duty', 'nullable', 'string', 'max:200'],
            'field_duty.agenda' => ['required_with:field_duty', 'nullable', 'string', 'max:500'],
            'field_duty.estimated_end' => ['required_with:field_duty', 'nullable', 'string', 'max:30'],
            'field_duty.party' => ['nullable', 'string', 'max:200'],
            'field_duty.letter_number' => ['nullable', 'string', 'max:100'],
            'field_duty.attachment_name' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array<string, mixed> */
    private static function proxyRules(): array
    {
        return [...self::commonRules(), 'employee_id' => ['required', 'string', 'max:64']];
    }

    /** @return array<string, mixed> */
    private static function commonRules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'event_type' => ['required', Rule::in(AttendanceEventType::values())],
            'device_time' => ['required', 'date'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'numeric', 'min:0'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'is_offline' => ['nullable', 'boolean'],
            'integrity' => ['nullable', 'array'],
            'integrity.rooted' => ['nullable', 'boolean'],
            'integrity.emulator' => ['nullable', 'boolean'],
            'integrity.mocked_location' => ['nullable', 'boolean'],
            'integrity.developer_mode' => ['nullable', 'boolean'],
        ];
    }
}
