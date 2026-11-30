<?php

namespace App\Services\Attendance\Fingerprint;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Enums\FingerprintConversionStatus;
use App\Enums\MachineIdMappingAction;
use App\Enums\MachineIdMatchMethod;
use App\Models\Employee;
use App\Models\FingerprintConversion;
use App\Models\FingerprintConversionScan;
use App\Models\MachineIdMapping;
use App\Models\MachineIdMappingHistory;
use App\Support\SubUnitAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PEMETAAN ID MESIN (tab Pemetaan & langkah Pencocokan). Pasangan tersimpan hanya pengecualian; baris "otomatis"
 * di daftar = ID mesin dari konversi yang cocok dengan No. Registrasi (tidak disimpan, id null).
 * Perubahan hanya berlaku untuk konversi berikutnya (konversi yang sudah diterapkan tidak dihitung ulang).
 * Setiap perubahan dicatat di riwayat per ID mesin (machine_id_mapping_histories) dan Log Audit (model Auditable).
 */
class MachineIdMappingService
{
    private const EMPLOYEE_RELATIONS = ['assignments.position', 'assignments.subUnit'];

    public function __construct(private FingerprintMatcher $matcher, private SubUnitAccess $access) {}

    /**
     * Simpan pasangan hasil konfirmasi di langkah Pencocokan (buat baru atau ganti pasangan ID yang sama).
     *
     * @param  list<array{machine_id: string, machine_name?: ?string, employee_id: ?string, match_method: string}>  $items
     * @return list<MachineIdMapping>
     */
    public function saveBulk(FingerprintConversion $conversion, array $items): array
    {
        $knownIds = $conversion->scans()->pluck('machine_id')->flip();
        foreach ($items as $index => $item) {
            if (! isset($knownIds[$item['machine_id']])) {
                throw ValidationException::withMessages(["items.{$index}.machine_id" => "ID mesin {$item['machine_id']} tidak ada di file konversi ini"]);
            }
            $this->ensureEmployeeChoice($item['employee_id'] ?? null, MachineIdMatchMethod::from($item['match_method']), "items.{$index}.employee_id");
        }

        return DB::transaction(function () use ($conversion, $items) {
            $saved = [];
            foreach ($items as $item) {
                $method = MachineIdMatchMethod::from($item['match_method']);
                $employeeId = $method === MachineIdMatchMethod::Ignored ? null : $item['employee_id'];
                $mapping = MachineIdMapping::query()->firstWhere('machine_id', $item['machine_id']);

                if ($mapping === null) {
                    $mapping = MachineIdMapping::create([
                        'machine_id' => $item['machine_id'],
                        'machine_name' => $item['machine_name'] ?? null,
                        'employee_id' => $employeeId,
                        'match_method' => $method,
                        'origin_conversion_id' => $conversion->id,
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                    ]);
                    $this->history($mapping, $method === MachineIdMatchMethod::Ignored ? MachineIdMappingAction::Ignored : MachineIdMappingAction::Created, null, $conversion->id);
                } else {
                    $this->change($mapping, $employeeId, $method, $conversion->id, $item['machine_name'] ?? null);
                }

                $saved[] = $mapping;
            }

            return $saved;
        });
    }

    /** Ubah karyawan pasangan / abaikan ID (PUT /machine-id-mappings/{id}). */
    public function update(MachineIdMapping $mapping, ?string $employeeId, MachineIdMatchMethod $method): MachineIdMapping
    {
        $this->ensureVisible($mapping);
        $this->ensureEmployeeChoice($employeeId, $method, 'employee_id');

        return DB::transaction(fn () => $this->change($mapping, $method === MachineIdMatchMethod::Ignored ? null : $employeeId, $method, null));
    }

    /** Lepas pasangan: ID kembali ke pencocokan otomatis lewat No. Registrasi ("Pakai Lagi" untuk ID yang diabaikan). */
    public function release(MachineIdMapping $mapping): void
    {
        $this->ensureVisible($mapping);

        DB::transaction(function () use ($mapping) {
            $this->history($mapping, MachineIdMappingAction::Released, $mapping->employee_id, null);
            $mapping->delete();
        });
    }

    /**
     * Daftar pemetaan (tab Pemetaan): pasangan tersimpan (manual) + ID otomatis dari konversi yang terlihat akun.
     *
     * @return array{counts: array{manual: int, auto: int, all: int}, items: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int}}
     */
    public function list(string $filter, ?string $search, int $page, int $perPage): array
    {
        $manual = $this->manualItems();
        $auto = $this->autoItems($manual->pluck('machine_id')->all());

        if (filled($search)) {
            $needle = mb_strtolower(trim($search));
            $matches = fn (array $item) => str_contains(mb_strtolower($item['machine_id'].' '.$item['machine_name'].' '
                .($item['employee']['name'] ?? '').' '.($item['employee']['registration_number'] ?? '')), $needle);
            $manual = $manual->filter($matches);
            $auto = $auto->filter($matches);
        }

        $items = match ($filter) {
            'manual' => $manual,
            'auto' => $auto,
            default => $manual->concat($auto),
        };
        $items = $items->sortBy(fn (array $item) => sprintf('%020s', $item['machine_id']))->values();

        return [
            'counts' => ['manual' => $manual->count(), 'auto' => $auto->count(), 'all' => $manual->count() + $auto->count()],
            'items' => $items->forPage($page, $perPage)->values()->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $items->count()],
        ];
    }

    /**
     * Riwayat satu pasangan (semua kejadian untuk ID mesin itu) + berapa konversi diterapkan yang memakainya.
     *
     * @return array<string, mixed>
     */
    public function historyOf(MachineIdMapping $mapping): array
    {
        $this->ensureVisible($mapping);
        $mapping->load(['employee' => fn ($query) => $query->with(self::EMPLOYEE_RELATIONS), 'creator', 'originConversion']);

        $entries = MachineIdMappingHistory::query()
            ->with(['employee', 'previousEmployee', 'originConversion', 'actor'])
            ->where('machine_id', $mapping->machine_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (MachineIdMappingHistory $entry) => [
                'id' => $entry->id,
                'action' => $entry->action->value,
                'description' => $this->describe($entry),
                'origin' => $entry->originConversion === null ? null : ['id' => $entry->originConversion->id, 'label' => $entry->originConversion->label()],
                'actor' => $entry->actor === null ? null : ['id' => $entry->actor->id, 'name' => $entry->actor->name],
                'created_at' => $entry->created_at?->toIso8601String(),
            ])
            ->all();

        $usedCount = FingerprintConversion::query()
            ->whereIn('status', [FingerprintConversionStatus::Applied, FingerprintConversionStatus::Superseded])
            ->where('applied_at', '>=', $mapping->created_at)
            ->whereHas('scans', fn ($query) => $query->where('machine_id', $mapping->machine_id))
            ->count();

        return ['mapping' => $this->manualItem($mapping), 'used_count' => $usedCount, 'entries' => $entries];
    }

    /**
     * Kandidat karyawan aktif (Casual & Daily Worker) dalam cakupan akun, urut kemiripan nama dengan nama di mesin.
     *
     * @return list<array{employee: array<string, mixed>, similarity: int}>
     */
    public function employeeOptions(?string $machineName, ?string $search): array
    {
        $employees = $this->access->scopeEmployees(Employee::query())
            ->with(self::EMPLOYEE_RELATIONS)
            ->where('active_status', EmployeeActiveStatus::Active)
            ->whereIn('employment_status', EmploymentStatus::dailyWageValues())
            ->get();

        return self::rankCandidates($employees, $machineName, $search, fn (Employee $employee) => $this->matcher->employeeSummary($employee));
    }

    /**
     * Urutkan kandidat menurut kemiripan nama. Tanpa $search: 10 teratas; dengan $search: yang nama / No. Reg-nya
     * memuat teks itu (maks. 20).
     *
     * @param  Collection<int, Employee>  $employees
     * @param  callable(Employee): array<string, mixed>  $summary
     * @return list<array{employee: array<string, mixed>, similarity: int}>
     */
    public static function rankCandidates(Collection $employees, ?string $machineName, ?string $search, callable $summary): array
    {
        if (filled($search)) {
            $needle = mb_strtolower(trim($search));
            $employees = $employees->filter(fn (Employee $employee) => str_contains(mb_strtolower($employee->name), $needle)
                || str_contains(mb_strtolower((string) $employee->registration_number), $needle));
        }

        return $employees
            ->map(fn (Employee $employee) => ['employee' => $employee, 'similarity' => FingerprintMatcher::similarity($machineName, $employee->name)])
            ->sortBy([['similarity', 'desc'], [fn (array $a, array $b) => strcmp($a['employee']->name, $b['employee']->name)]])
            ->take(filled($search) ? 20 : 10)
            ->map(fn (array $candidate) => ['employee' => $summary($candidate['employee']), 'similarity' => $candidate['similarity']])
            ->values()
            ->all();
    }

    /** Bentuk satu pasangan tersimpan untuk respons. */
    public function manualItem(MachineIdMapping $mapping): array
    {
        return [
            'id' => $mapping->id,
            'machine_id' => $mapping->machine_id,
            'machine_name' => $mapping->machine_name,
            'employee' => $mapping->employee === null ? null : $this->matcher->employeeSummary($mapping->employee),
            'match_method' => $mapping->match_method->value,
            'created_by' => $mapping->creator === null ? null : ['id' => $mapping->creator->id, 'name' => $mapping->creator->name],
            'created_at' => $mapping->created_at?->toIso8601String(),
            'origin_conversion' => $mapping->originConversion === null ? null : ['id' => $mapping->originConversion->id, 'label' => $mapping->originConversion->label()],
        ];
    }

    /** 403 kalau pasangan di luar cakupan akun (Admin Sub Unit: karyawan dikelola, atau ID diabaikan dari konversi sub unitnya). */
    public function ensureVisible(MachineIdMapping $mapping): void
    {
        if (! $this->isVisible($mapping)) {
            SubUnitAccess::deny();
        }
    }

    private function isVisible(MachineIdMapping $mapping): bool
    {
        if (! $this->access->isLimited()) {
            return true;
        }

        return $mapping->employee_id !== null
            ? $this->access->managesEmployee($mapping->employee_id)
            : $mapping->originConversion?->sub_unit_id === $this->access->subUnitId;
    }

    private function change(MachineIdMapping $mapping, ?string $employeeId, MachineIdMatchMethod $method, ?string $originConversionId, ?string $machineName = null): MachineIdMapping
    {
        $previousEmployeeId = $mapping->employee_id;
        $mapping->fill([
            'employee_id' => $employeeId,
            'match_method' => $method,
            'machine_name' => $machineName ?? $mapping->machine_name,
            'updated_by' => auth()->id(),
        ]);
        if (! $mapping->isDirty(['employee_id', 'match_method'])) {
            $mapping->save();

            return $mapping;
        }
        $mapping->save();

        $this->history($mapping, $method === MachineIdMatchMethod::Ignored ? MachineIdMappingAction::Ignored : MachineIdMappingAction::Changed, $previousEmployeeId, $originConversionId);

        return $mapping;
    }

    private function history(MachineIdMapping $mapping, MachineIdMappingAction $action, ?string $previousEmployeeId, ?string $originConversionId): void
    {
        MachineIdMappingHistory::create([
            'machine_id' => $mapping->machine_id,
            'action' => $action,
            'employee_id' => $action === MachineIdMappingAction::Released ? null : $mapping->employee_id,
            'previous_employee_id' => $previousEmployeeId,
            'match_method' => $action === MachineIdMappingAction::Released ? null : $mapping->match_method,
            'origin_conversion_id' => $originConversionId,
            'actor_id' => auth()->id(),
        ]);
    }

    private function describe(MachineIdMappingHistory $entry): string
    {
        $name = fn (?Employee $employee) => $employee === null ? '-' : $employee->name.($employee->registration_number ? " ({$employee->registration_number})" : '');

        return match ($entry->action) {
            MachineIdMappingAction::Created => $entry->match_method === MachineIdMatchMethod::ManualNameConfirmed
                ? 'Nama dikonfirmasi: '.$name($entry->employee)
                : 'Dipasangkan ke '.$name($entry->employee),
            MachineIdMappingAction::Changed => $entry->previousEmployee === null
                ? 'Dipasangkan ke '.$name($entry->employee)
                : 'Diubah dari '.$name($entry->previousEmployee).' ke '.$name($entry->employee),
            MachineIdMappingAction::Ignored => 'ID diabaikan',
            MachineIdMappingAction::Released => 'Pasangan dilepas; kembali ke pencocokan No. Registrasi',
        };
    }

    /** Karyawan wajib dipilih kecuali diabaikan, dan harus dalam cakupan akun. */
    private function ensureEmployeeChoice(?string $employeeId, MachineIdMatchMethod $method, string $field): void
    {
        if ($method === MachineIdMatchMethod::Ignored) {
            return;
        }
        if ($employeeId === null) {
            throw ValidationException::withMessages([$field => 'Karyawan wajib dipilih kecuali ID diabaikan']);
        }
        if (! Employee::query()->whereKey($employeeId)->exists() || ! $this->access->managesEmployee($employeeId)) {
            throw ValidationException::withMessages([$field => 'Karyawan tidak ditemukan atau di luar cakupan akun Anda']);
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private function manualItems(): Collection
    {
        return MachineIdMapping::query()
            ->with(['employee' => fn ($query) => $query->with(self::EMPLOYEE_RELATIONS), 'creator', 'originConversion'])
            ->get()
            ->filter(fn (MachineIdMapping $mapping) => $this->isVisible($mapping))
            ->map(fn (MachineIdMapping $mapping) => $this->manualItem($mapping))
            ->values();
    }

    /**
     * ID mesin dari konversi yang terlihat akun, belum punya pasangan tersimpan, dan cocok dengan No. Registrasi
     * karyawan dikelola. Nama mesin = nama di konversi terbaru; konversi asal = konversi pertama yang memuatnya.
     *
     * @param  list<string>  $mappedIds
     * @return Collection<int, array<string, mixed>>
     */
    private function autoItems(array $mappedIds): Collection
    {
        $seen = FingerprintConversionScan::query()
            ->join('fingerprint_conversions as c', 'c.id', '=', 'fingerprint_conversion_scans.fingerprint_conversion_id')
            ->when($this->access->isLimited(), fn ($query) => $query->where('c.sub_unit_id', $this->access->subUnitId))
            ->whereNotIn('fingerprint_conversion_scans.machine_id', $mappedIds)
            ->orderBy('c.created_at')
            ->get(['fingerprint_conversion_scans.machine_id', 'fingerprint_conversion_scans.machine_name', 'c.id as conversion_id']);

        $byId = [];
        foreach ($seen as $row) {
            $byId[$row->machine_id] ??= ['origin' => $row->conversion_id];
            $byId[$row->machine_id]['machine_name'] = $row->machine_name;
        }
        if ($byId === []) {
            return collect();
        }

        $employees = $this->access->scopeEmployees(Employee::query())
            ->with(self::EMPLOYEE_RELATIONS)
            ->whereIn('registration_number', array_map('strval', array_keys($byId)))
            ->get()
            ->keyBy('registration_number');
        $origins = FingerprintConversion::query()->whereIn('id', array_unique(array_column($byId, 'origin')))->get()->keyBy('id');

        return collect($byId)
            ->filter(fn (array $row, string|int $machineId) => $employees->has((string) $machineId))
            ->map(fn (array $row, string|int $machineId) => [
                'id' => null,
                'machine_id' => (string) $machineId,
                'machine_name' => $row['machine_name'],
                'employee' => $this->matcher->employeeSummary($employees->get((string) $machineId)),
                'match_method' => null,
                'created_by' => null,
                'created_at' => null,
                'origin_conversion' => ($origin = $origins->get($row['origin'])) === null ? null : ['id' => $origin->id, 'label' => $origin->label()],
            ])
            ->values();
    }
}
