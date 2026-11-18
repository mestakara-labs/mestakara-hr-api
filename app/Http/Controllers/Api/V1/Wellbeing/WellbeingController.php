<?php

namespace App\Http\Controllers\Api\V1\Wellbeing;

use App\Enums\Ability;
use App\Enums\Mood;
use App\Enums\WellbeingNoteStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WellbeingNote;
use App\Models\WellbeingNoteAccessLog;
use App\Models\WorkGroupMember;
use App\Services\Wellbeing\WellbeingService;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * MOOD & CURHAT (Bagian D, ability mood.lihat = Admin SDM).
 *
 *   GET   /wellbeing/summary?from=&to=&sub_unit_id=&event_type=all|clock_in|clock_out
 *   GET   /wellbeing/notes?from=&to=&status=&mood=&tag=&anonymous=&sub_unit_id=&search=&page=   (tidak dicatat)
 *   GET   /wellbeing/notes/{note}     detail; dicatat "opened", status new → read
 *   PATCH /wellbeing/notes/{note}     { status, follow_up_owner_id?, follow_up_note? }; dicatat di log akses
 *
 * Bawaan rentang: 30 hari terakhir. Curhat anonim tidak pernah menampilkan karyawan atau jam.
 */
class WellbeingController extends Controller
{
    public function __construct(private WellbeingService $wellbeing) {}

    /**
     * Rekap mood & curhat
     */
    public function summary(Request $request): JsonResponse
    {
        return ApiResponse::success($this->wellbeing->summary($this->filters($request)), 'Rekap mood & curhat.');
    }

    /**
     * Daftar curhat
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $query = $this->wellbeing->noteQuery($filters)
            ->with(['employee'])
            ->orderByDesc('received_date')
            ->orderByDesc('received_at')
            ->orderBy('id');

        $page = Paginated::of($query, $request->input('per_page'), $request->input('page'), fn (WellbeingNote $note) => $note);
        $groups = $this->workGroupNames(collect($page['items']));
        $page['items'] = array_map(fn (WellbeingNote $note) => $this->item($note, $groups), $page['items']);

        return ApiResponse::success($page, 'Daftar curhat.');
    }

    /**
     * Detail curhat
     *
     * Membuka detail dicatat di log akses; status Baru otomatis menjadi Dibaca.
     */
    public function show(Request $request, WellbeingNote $note): JsonResponse
    {
        $this->wellbeing->open($note, $request->user());

        return ApiResponse::success($this->detail($note->refresh()), 'Detail curhat.');
    }

    /**
     * Ubah status curhat
     *
     * needs_follow_up mengisi due_at = 2 hari kerja. Penanggung jawab harus akun Admin SDM (mood.lihat).
     */
    public function update(Request $request, WellbeingNote $note): JsonResponse
    {
        $input = $request->validate([
            'status' => ['required', Rule::in(WellbeingNoteStatus::values())],
            'follow_up_owner_id' => ['sometimes', 'nullable', 'string', 'exists:users,id'],
            'follow_up_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        if (filled($input['follow_up_owner_id'] ?? null) && ! User::query()->find($input['follow_up_owner_id'])?->hasAbility(Ability::WellbeingView)) {
            throw ValidationException::withMessages(['follow_up_owner_id' => 'Penanggung jawab harus akun Admin SDM']);
        }

        $note = $this->wellbeing->update($note, $input, $request->user());

        return ApiResponse::success($this->detail($note), 'Curhat berhasil diperbarui.');
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sub_unit_id' => ['nullable', 'string'],
            'event_type' => ['nullable', 'in:all,clock_in,clock_out'],
            'status' => ['nullable', Rule::in(WellbeingNoteStatus::values())],
            'mood' => ['nullable', Rule::in(Mood::values())],
            'tag' => ['nullable', 'string', 'max:60'],
            'anonymous' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);
        $to = $request->input('to') ?? LocalTime::today()->toDateString();

        return [
            'from' => $request->input('from') ?? LocalTime::today()->subDays(29)->toDateString(),
            'to' => $to,
            'sub_unit_id' => $request->input('sub_unit_id'),
            'event_type' => $request->input('event_type') ?? 'all',
            'status' => $request->input('status'),
            'mood' => $request->input('mood'),
            'tag' => $request->input('tag'),
            'anonymous' => $request->has('anonymous') ? $request->boolean('anonymous') : null,
            'search' => $request->input('search'),
        ];
    }

    /**
     * Nama regu karyawan pada tanggal curhat (curhat bernama saja): [id curhat => nama].
     *
     * @return array<string, string>
     */
    private function workGroupNames($notes): array
    {
        $named = $notes->filter(fn (WellbeingNote $note) => $note->employee_id !== null);
        $members = WorkGroupMember::query()->with('workGroup:id,name')->whereIn('employee_id', $named->pluck('employee_id')->unique())->get()->groupBy('employee_id');

        $result = [];
        foreach ($named as $note) {
            $member = $members->get($note->employee_id)?->first(fn (WorkGroupMember $member) => $member->isActiveOn($note->received_date->toDateString()));
            if ($member !== null) {
                $result[$note->id] = $member->workGroup->name;
            }
        }

        return $result;
    }

    /** @param  array<string, string>  $groups */
    private function item(WellbeingNote $note, array $groups): array
    {
        return [
            'id' => $note->id,
            'received' => [
                'date' => $note->received_date->toDateString(),
                'part_of_day' => $note->received_part_of_day,
                'time' => $note->received_at === null ? null : LocalTime::wallClockOf($note->received_at)->format('H:i'),
            ],
            'event_type' => $note->event_type,
            'employee' => $note->employee === null ? null : [
                'id' => $note->employee->id,
                'name' => $note->employee->name,
                'work_group_name' => $groups[$note->id] ?? null,
            ],
            'mood' => $note->mood?->value,
            'text' => $note->text,
            'tags' => $note->tags ?? [],
            'is_anonymous' => $note->is_anonymous,
            'status' => $note->status->value,
            'due_at' => $note->due_at?->toIso8601String(),
            'anonymized_at' => $note->anonymized_at?->toIso8601String(),
        ];
    }

    private function detail(WellbeingNote $note): array
    {
        $note->load(['employee', 'followUpOwner', 'accessLogs' => fn ($logs) => $logs->latest('created_at')]);

        return [
            ...$this->item($note, $this->workGroupNames(collect([$note]))),
            'follow_up_owner' => $note->followUpOwner === null ? null : ['id' => $note->followUpOwner->id, 'name' => $note->followUpOwner->name],
            'follow_up_note' => $note->follow_up_note,
            'access_logs' => $note->accessLogs->map(fn (WellbeingNoteAccessLog $log) => [
                'user_name' => $log->user_name,
                'action' => $log->action,
                'detail' => $log->detail,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
