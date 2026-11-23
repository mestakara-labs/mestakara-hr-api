<?php

namespace App\Services\Wellbeing;

use App\Enums\Mood;
use App\Enums\WellbeingNoteStatus;
use App\Models\AttendanceEvent;
use App\Models\User;
use App\Models\WellbeingNote;
use App\Models\WellbeingNoteAccessLog;
use App\Models\WorkGroupMember;
use App\Support\LocalTime;
use App\Support\WorkingDays;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * MOOD & CURHAT di web (Bagian D, hanya mood.lihat = Admin SDM). Atasan TIDAK melihat rekap mood timnya (keputusan
 * pemilik). Akses detail & perubahan curhat dicatat di wellbeing_note_access_logs, bukan audit log umum.
 */
class WellbeingService
{
    /** Pilihan cepat "Ingin diskusi dengan atasan" (mobile/lib/features/wellbeing). */
    public const SUPERVISOR_TALK_TAG = 'Ingin diskusi dengan atasan';

    /** Batas tindak lanjut curhat "Perlu Tindak Lanjut": 2 hari kerja. */
    public const FOLLOW_UP_WORKING_DAYS = 2;

    /** Curhat disimpan 1 tahun, lalu dianonimkan. */
    public const RETENTION_YEARS = 1;

    /**
     * @param  array{from: string, to: string, sub_unit_id: ?string, event_type: string}  $filters
     */
    public function summary(array $filters): array
    {
        $events = $this->moodEvents($filters['from'], $filters['to'], $filters);
        $withMood = $events->whereNotNull('mood');
        $dominant = $this->dominant($withMood);

        $days = (int) Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to'])) + 1;
        $previousTo = Carbon::parse($filters['from'])->subDay();
        $previous = $this->dominantShare($this->moodEvents($previousTo->copy()->subDays($days - 1)->toDateString(), $previousTo->toDateString(), $filters)->whereNotNull('mood'), $dominant['mood']);

        $notes = $this->noteQuery($filters)->get(['id', 'is_anonymous', 'status', 'tags']);

        return [
            'events_total' => $events->count(),
            'events_with_mood' => $withMood->count(),
            'dominant' => $dominant['mood'] === null ? null : [
                'mood' => $dominant['mood'],
                'share' => $dominant['share'],
                'change_vs_previous' => $previous === null ? null : round($dominant['share'] - $previous, 1),
            ],
            'notes' => [
                'total' => $notes->count(),
                'anonymous' => $notes->where('is_anonymous', true)->count(),
                'named' => $notes->where('is_anonymous', false)->count(),
                'new' => $notes->where('status', WellbeingNoteStatus::New)->count(),
                'read' => $notes->where('status', WellbeingNoteStatus::Read)->count(),
                'follow_up' => $notes->where('status', WellbeingNoteStatus::NeedsFollowUp)->count(),
                'done' => $notes->where('status', WellbeingNoteStatus::Done)->count(),
            ],
            'needs_follow_up' => [
                'count' => $notes->where('status', WellbeingNoteStatus::NeedsFollowUp)->count(),
                'wants_supervisor_talk' => $notes->filter(fn (WellbeingNote $note) => in_array(self::SUPERVISOR_TALK_TAG, $note->tags ?? [], true))->count(),
            ],
            'daily' => $this->daily($withMood, $filters['from'], $filters['to']),
            'by_work_group' => $this->byWorkGroup($withMood),

            // --- Desain v2 (tab Mood & Curhat di Rekap Daftar Hadir) ---
            'mood_coverage' => [
                'rate' => $events->isEmpty() ? 0 : (int) round($withMood->count() / $events->count() * 100),
                'with_mood' => $withMood->count(),
                'events' => $events->count(),
                'clock_in' => $withMood->where('event_type', 'clock_in')->count(),
                'clock_out' => $withMood->where('event_type', 'clock_out')->count(),
                'without_mood' => $events->count() - $withMood->count(),
                'employees' => $withMood->pluck('employee_id')->unique()->count(),
            ],
            'mood_distribution' => [
                'top' => $dominant['mood'],
                'top_rate' => (int) round($dominant['share']),
                'top_change_rate' => $dominant['mood'] === null || $previous === null ? null : (int) round($dominant['share'] - $previous),
                'counts' => collect(Mood::values())->mapWithKeys(fn (string $mood) => [$mood => $withMood->where('mood', $mood)->count()])->all(),
            ],
            'follow_up' => $this->followUp($filters),
            'by_day' => $this->byDay($withMood, $filters['from'], $filters['to']),
        ];
    }

    /**
     * Kartu tindak lanjut: curhat yang masih perlu ditindaklanjuti, per topik (tag), dan rata-rata hari sampai statusnya
     * pertama kali diubah admin.
     *
     * @return array{open: int, by_topic: list<array{label: string, count: int}>, avg_response_days: ?float}
     */
    private function followUp(array $filters): array
    {
        $notes = $this->noteQuery($filters)->with(['accessLogs' => fn ($logs) => $logs->where('action', WellbeingNoteAccessLog::STATUS_CHANGED)->oldest('created_at')])->get();
        $open = $notes->where('status', WellbeingNoteStatus::NeedsFollowUp);
        $responses = $notes
            ->map(fn (WellbeingNote $note) => ($log = $note->accessLogs->first()) === null ? null
                : max(0, $note->received_date->diffInDays(LocalTime::wallClockOf($log->created_at)->startOfDay())))
            ->filter(fn ($days) => $days !== null);

        return [
            'open' => $open->count(),
            'by_topic' => $open->flatMap(fn (WellbeingNote $note) => $note->tags ?? [])
                ->countBy()
                ->sortDesc()
                ->map(fn (int $count, string $label) => ['label' => $label, 'count' => $count])
                ->values()
                ->all(),
            'avg_response_days' => $responses->isEmpty() ? null : round($responses->avg(), 1),
        ];
    }

    /** @return list<array{date: string, clock_in: array<string, int>, clock_out: array<string, int>}> */
    private function byDay(Collection $events, string $from, string $to): array
    {
        $byDate = $events->groupBy(fn (AttendanceEvent $event) => $event->work_date->toDateString());
        $counts = fn (Collection $dayEvents) => collect(Mood::values())->mapWithKeys(fn (string $mood) => [$mood => $dayEvents->where('mood', $mood)->count()])->all();
        $days = [];
        for ($day = Carbon::parse($from); $day->lessThanOrEqualTo(Carbon::parse($to)); $day->addDay()) {
            $dayEvents = $byDate->get($day->toDateString(), collect());
            $days[] = [
                'date' => $day->toDateString(),
                'clock_in' => $counts($dayEvents->where('event_type', 'clock_in')),
                'clock_out' => $counts($dayEvents->where('event_type', 'clock_out')),
            ];
        }

        return $days;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<WellbeingNote>
     */
    public function noteQuery(array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return WellbeingNote::query()
            ->whereDateBetween('received_date', $filters['from'], $filters['to'])
            ->when($filters['sub_unit_id'] ?? null, fn (Builder $query, string $subUnitId) => $query->where('sub_unit_id', $subUnitId))
            // Regu pada tanggal curhat; curhat anonim (tanpa karyawan) tidak ikut saringan regu.
            ->when($filters['work_group_id'] ?? null, fn (Builder $query, string $groupId) => $query->whereExists(fn (QueryBuilder $member) => $member
                ->select(DB::raw(1))
                ->from('work_group_members')
                ->whereColumn('work_group_members.employee_id', 'wellbeing_notes.employee_id')
                ->where('work_group_members.work_group_id', $groupId)
                ->whereRaw('DATE(work_group_members.start_date) <= DATE(wellbeing_notes.received_date)')
                ->where(fn (QueryBuilder $end) => $end->whereNull('work_group_members.end_date')
                    ->orWhereRaw('DATE(work_group_members.end_date) >= DATE(wellbeing_notes.received_date)'))))
            ->when(($filters['event_type'] ?? 'all') !== 'all', fn (Builder $query) => $query->where('event_type', $filters['event_type']))
            // status / mood / tag / anonymous: satu nilai atau daftar (salah satu cocok).
            ->when((array) ($filters['status'] ?? []) !== [], fn (Builder $query) => $query->whereIn('status', (array) $filters['status']))
            ->when((array) ($filters['mood'] ?? []) !== [], fn (Builder $query) => $query->whereIn('mood', (array) $filters['mood']))
            ->when((array) ($filters['tag'] ?? []) !== [], fn (Builder $query) => $query->where(function (Builder $any) use ($filters) {
                foreach ((array) $filters['tag'] as $tag) {
                    $any->orWhere('tags', 'like', '%'.json_encode($tag, JSON_UNESCAPED_UNICODE).'%');
                }
            }))
            ->when(count(array_unique(array_map('boolval', (array) ($filters['anonymous'] ?? [])))) === 1,
                fn (Builder $query) => $query->where('is_anonymous', (bool) ((array) $filters['anonymous'])[0]))
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(text) LIKE ?', ['%'.mb_strtolower($search).'%']));
    }

    /** Buka detail: dicatat "opened"; status Baru → Dibaca. */
    public function open(WellbeingNote $note, User $user): WellbeingNote
    {
        return DB::transaction(function () use ($note, $user) {
            $this->log($note, $user, WellbeingNoteAccessLog::OPENED);
            if ($note->status === WellbeingNoteStatus::New) {
                $note->update(['status' => WellbeingNoteStatus::Read]);
            }

            return $note;
        });
    }

    /**
     * Ubah status / penanggung jawab / catatan tindak lanjut. Perlu Tindak Lanjut → due_at = 2 hari kerja.
     *
     * @param  array{status: string, follow_up_owner_id?: ?string, follow_up_note?: ?string}  $input
     */
    public function update(WellbeingNote $note, array $input, User $user): WellbeingNote
    {
        return DB::transaction(function () use ($note, $input, $user) {
            $status = WellbeingNoteStatus::from($input['status']);
            $values = ['status' => $status];

            if ($status === WellbeingNoteStatus::NeedsFollowUp && $note->status !== WellbeingNoteStatus::NeedsFollowUp) {
                $values['due_at'] = WorkingDays::add(now(), self::FOLLOW_UP_WORKING_DAYS);
            }
            if (array_key_exists('follow_up_owner_id', $input)) {
                $values['follow_up_owner_id'] = $input['follow_up_owner_id'];
            }
            if (array_key_exists('follow_up_note', $input)) {
                $values['follow_up_note'] = $input['follow_up_note'];
            }

            $oldStatus = $note->status;
            $oldNote = $note->follow_up_note;
            $oldOwner = $note->follow_up_owner_id;
            $note->update($values);

            if ($oldStatus !== $status || $oldOwner !== $note->follow_up_owner_id) {
                $this->log($note, $user, WellbeingNoteAccessLog::STATUS_CHANGED, "{$oldStatus->value} → {$status->value}");
            }
            if (array_key_exists('follow_up_note', $values) && $oldNote !== $note->follow_up_note) {
                $this->log($note, $user, WellbeingNoteAccessLog::NOTE_CHANGED);
            }

            return $note->refresh();
        });
    }

    /** Anonimkan curhat berumur lebih dari 1 tahun (job harian). Hasil: jumlah curhat yang dianonimkan. */
    public function anonymizeExpired(): int
    {
        return WellbeingNote::query()
            ->whereNull('anonymized_at')
            ->whereDate('received_date', '<', LocalTime::today()->subYears(self::RETENTION_YEARS)->toDateString())
            ->update([
                'attendance_event_id' => null,
                'employee_id' => null,
                'follow_up_owner_id' => null,
                'received_at' => null,
                'anonymized_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function log(WellbeingNote $note, User $user, string $action, ?string $detail = null): void
    {
        WellbeingNoteAccessLog::query()->create([
            'wellbeing_note_id' => $note->id,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'action' => $action,
            'detail' => $detail,
        ]);
    }

    /**
     * Absen sendiri yang diterima dalam rentang itu (mood ada di absen; absen oleh atasan tanpa mood).
     *
     * @return Collection<int, AttendanceEvent>
     */
    private function moodEvents(string $from, string $to, array $filters): Collection
    {
        return AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereNull('recorded_by')
            ->whereDateBetween('work_date', $from, $to)
            ->when(($filters['event_type'] ?? 'all') !== 'all', fn (Builder $query) => $query->where('event_type', $filters['event_type']))
            ->when($filters['sub_unit_id'] ?? null, fn (Builder $query, string $subUnitId) => $query->whereExists(fn (QueryBuilder $assignment) => $assignment
                ->select(DB::raw(1))
                ->from('position_assignments')
                ->whereColumn('position_assignments.employee_id', 'attendance_events.employee_id')
                ->where('position_assignments.sub_unit_id', $subUnitId)
                ->whereColumn('position_assignments.start_date', '<=', 'attendance_events.work_date')
                ->where(fn (QueryBuilder $end) => $end->whereNull('position_assignments.end_date')
                    ->orWhereColumn('position_assignments.end_date', '>=', 'attendance_events.work_date'))))
            ->when($filters['work_group_id'] ?? null, fn (Builder $query, string $groupId) => $query->whereExists(fn (QueryBuilder $member) => $member
                ->select(DB::raw(1))
                ->from('work_group_members')
                ->whereColumn('work_group_members.employee_id', 'attendance_events.employee_id')
                ->where('work_group_members.work_group_id', $groupId)
                ->whereRaw('DATE(work_group_members.start_date) <= DATE(attendance_events.work_date)')
                ->where(fn (QueryBuilder $end) => $end->whereNull('work_group_members.end_date')
                    ->orWhereRaw('DATE(work_group_members.end_date) >= DATE(attendance_events.work_date)'))))
            ->get(['id', 'employee_id', 'work_date', 'event_type', 'mood']);
    }

    /** @return array{mood: ?string, share: float} */
    private function dominant(Collection $events): array
    {
        if ($events->isEmpty()) {
            return ['mood' => null, 'share' => 0.0];
        }

        $counts = $events->countBy('mood')->sortDesc();
        $mood = (string) $counts->keys()->first();

        return ['mood' => $mood, 'share' => round($counts->first() / $events->count() * 100, 1)];
    }

    private function dominantShare(Collection $events, ?string $mood): ?float
    {
        if ($mood === null || $events->isEmpty()) {
            return null;
        }

        return round($events->where('mood', $mood)->count() / $events->count() * 100, 1);
    }

    /** @return list<array{date: string, counts: array<string, int>}> */
    private function daily(Collection $events, string $from, string $to): array
    {
        $byDate = $events->groupBy(fn (AttendanceEvent $event) => $event->work_date->toDateString());
        $days = [];
        for ($day = Carbon::parse($from); $day->lessThanOrEqualTo(Carbon::parse($to)); $day->addDay()) {
            $dayEvents = $byDate->get($day->toDateString(), collect());
            $days[] = [
                'date' => $day->toDateString(),
                'counts' => collect(Mood::values())->mapWithKeys(fn (string $mood) => [$mood => $dayEvents->where('mood', $mood)->count()])->all(),
            ];
        }

        return $days;
    }

    /** @return list<array<string, mixed>> */
    private function byWorkGroup(Collection $events): array
    {
        $members = WorkGroupMember::query()
            ->with('workGroup.subUnit')
            ->whereIn('employee_id', $events->pluck('employee_id')->unique())
            ->get()
            ->groupBy('employee_id');

        $groups = [];
        foreach ($events as $event) {
            $day = $event->work_date->toDateString();
            $member = $members->get($event->employee_id)?->first(fn (WorkGroupMember $member) => $member->isActiveOn($day));
            if ($member === null) {
                continue;
            }
            $group = $member->workGroup;
            $groups[$group->id] ??= ['work_group' => ['id' => $group->id, 'name' => $group->name], 'sub_unit_name' => $group->subUnit?->name, 'total' => 0, 'tired_stress' => 0];
            $groups[$group->id]['total']++;
            if (in_array($event->mood, [Mood::Tired->value, Mood::Stressed->value], true)) {
                $groups[$group->id]['tired_stress']++;
            }
        }

        return collect($groups)
            ->map(fn (array $row) => [
                // id, name, tired_stressed_rate = bentuk desain v2; work_group, total, tired_stress_rate = bentuk lama.
                'id' => $row['work_group']['id'],
                'name' => $row['work_group']['name'],
                'tired_stressed_rate' => (int) round($row['tired_stress'] / $row['total'] * 100),
                'work_group' => $row['work_group'],
                'sub_unit_name' => $row['sub_unit_name'],
                'total' => $row['total'],
                'tired_stress_rate' => round($row['tired_stress'] / $row['total'] * 100, 1),
            ])
            ->sortByDesc('tired_stress_rate')
            ->values()
            ->all();
    }
}
