<?php

namespace App\Services\Mobile;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * POHON ATASAN–BAWAHAN dari relasi jabatan (assignment_supervisors), pada SATU TANGGAL (PRD 4.4, 5, 8.3):
 *
 *   - Semua status penugasan berlaku (Definitif, Penugasan, Pj, Plt, Plh, Ptr).
 *   - Seluruh keturunan: bawahan langsung dan bawahan dari bawahan.
 *   - Penugasan atasan yang sudah BERAKHIR pada tanggal itu dilewati: wewenang naik satu level ke atasan penugasan itu,
 *     berulang sampai ketemu penugasan yang berjalan (tautan penugasan yang berakhir tetap utuh).
 *   - Tanggal acuan = tanggal kejadian (absen) / tanggal pengajuan, bukan tanggal sinkron.
 *
 * Tautan atasan tidak berriwayat tanggal; yang dicek per tanggal adalah masa berlaku penugasannya.
 * Penyaringan status kepegawaian (mis. hanya Casual) dan status aktif karyawan dilakukan pemanggil.
 * Graf dimuat sekali per permintaan (didaftarkan satu instance per request di AppServiceProvider).
 */
class SupervisorTree
{
    /** @var array<string, array{employee_id: string, start: string, end: ?string}>|null */
    private ?array $assignments = null;

    /** @var array<string, list<string>> penugasan atasan → penugasan bawahan langsung */
    private array $children = [];

    /** @var array<string, list<string>> penugasan bawahan → penugasan atasan langsung */
    private array $parents = [];

    /** @var array<string, list<string>> karyawan → penugasannya */
    private array $byEmployee = [];

    /**
     * Semua bawahan (seluruh keturunan) karyawan ini pada tanggal itu. Tanpa dirinya sendiri.
     *
     * @return list<string> id karyawan
     */
    public function subordinateIdsOf(string $employeeId, Carbon|string $date): array
    {
        $day = $this->day($date);
        $queue = $this->activeAssignmentIdsOf($employeeId, $day);
        $visited = array_fill_keys($queue, true);
        $result = [];

        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($this->children[$current] ?? [] as $child) {
                if (isset($visited[$child])) {
                    continue;
                }
                $visited[$child] = true;
                $assignment = $this->assignments[$child];
                if ($this->isActive($assignment, $day)) {
                    $result[$assignment['employee_id']] = true;
                    $queue[] = $child;
                } elseif ($assignment['end'] !== null && $assignment['end'] < $day) {
                    // Penugasan perantara sudah berakhir: bawahannya naik ke kita.
                    $queue[] = $child;
                }
            }
        }
        unset($result[$employeeId]);

        return array_keys($result);
    }

    /**
     * Bawahan LANGSUNG (level aktif terdekat; penugasan perantara yang berakhir dilewati) pada tanggal itu.
     *
     * @return list<string> id karyawan
     */
    public function directSubordinateIdsOf(string $employeeId, Carbon|string $date): array
    {
        $day = $this->day($date);
        $queue = $this->activeAssignmentIdsOf($employeeId, $day);
        $visited = array_fill_keys($queue, true);
        $result = [];

        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($this->children[$current] ?? [] as $child) {
                if (isset($visited[$child])) {
                    continue;
                }
                $visited[$child] = true;
                $assignment = $this->assignments[$child];
                if ($this->isActive($assignment, $day)) {
                    $result[$assignment['employee_id']] = true;
                } elseif ($assignment['end'] !== null && $assignment['end'] < $day) {
                    $queue[] = $child;
                }
            }
        }
        unset($result[$employeeId]);

        return array_keys($result);
    }

    /**
     * Semua atasan (seluruh leluhur) karyawan ini pada tanggal itu = yang boleh mengabsenkan / menyetujui.
     *
     * @return list<string> id karyawan
     */
    public function ancestorIdsOf(string $employeeId, Carbon|string $date): array
    {
        return $this->climb($employeeId, $this->day($date), false);
    }

    /**
     * Atasan langsung yang berlaku (level aktif terdekat) pada tanggal itu, untuk notifikasi pengajuan.
     *
     * @return list<string> id karyawan
     */
    public function directSupervisorIdsOf(string $employeeId, Carbon|string $date): array
    {
        return $this->climb($employeeId, $this->day($date), true);
    }

    /** $supervisorId atasan (leluhur mana pun) dari $employeeId pada tanggal itu? */
    public function isSupervisorOf(string $supervisorId, string $employeeId, Carbon|string $date): bool
    {
        return in_array($supervisorId, $this->ancestorIdsOf($employeeId, $date), true);
    }

    /**
     * Gabungan atasan dari semua karyawan itu (untuk menghitung siapa saja yang punya bawahan tertentu).
     *
     * @param  list<string>  $employeeIds
     * @return array<string, true> id karyawan atasan
     */
    public function supervisorIdSetOf(array $employeeIds, Carbon|string $date): array
    {
        $set = [];
        foreach ($employeeIds as $employeeId) {
            foreach ($this->ancestorIdsOf($employeeId, $date) as $ancestor) {
                $set[$ancestor] = true;
            }
        }

        return $set;
    }

    /** @return list<string> */
    private function climb(string $employeeId, string $day, bool $nearestOnly): array
    {
        $queue = $this->activeAssignmentIdsOf($employeeId, $day);
        $visited = array_fill_keys($queue, true);
        $result = [];

        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($this->parents[$current] ?? [] as $parent) {
                if (isset($visited[$parent])) {
                    continue;
                }
                $visited[$parent] = true;
                $assignment = $this->assignments[$parent];
                if ($this->isActive($assignment, $day)) {
                    $result[$assignment['employee_id']] = true;
                    if (! $nearestOnly) {
                        $queue[] = $parent;
                    }
                } elseif ($assignment['end'] !== null && $assignment['end'] < $day) {
                    // Penugasan atasan sudah berakhir: naik satu level.
                    $queue[] = $parent;
                }
            }
        }
        unset($result[$employeeId]);

        return array_keys($result);
    }

    /** @return list<string> */
    private function activeAssignmentIdsOf(string $employeeId, string $day): array
    {
        $this->load();
        $ids = [];
        foreach ($this->byEmployee[$employeeId] ?? [] as $id) {
            if ($this->isActive($this->assignments[$id], $day)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @param  array{employee_id: string, start: string, end: ?string}  $assignment */
    private function isActive(array $assignment, string $day): bool
    {
        return $assignment['start'] <= $day && ($assignment['end'] === null || $assignment['end'] >= $day);
    }

    private function day(Carbon|string $date): string
    {
        return Carbon::parse($date)->toDateString();
    }

    private function load(): void
    {
        if ($this->assignments !== null) {
            return;
        }

        $this->assignments = [];
        foreach (DB::table('position_assignments')->get(['id', 'employee_id', 'start_date', 'end_date']) as $row) {
            $this->assignments[$row->id] = [
                'employee_id' => $row->employee_id,
                'start' => substr((string) $row->start_date, 0, 10),
                'end' => $row->end_date === null ? null : substr((string) $row->end_date, 0, 10),
            ];
            $this->byEmployee[$row->employee_id][] = $row->id;
        }

        foreach (DB::table('assignment_supervisors')->get(['assignment_id', 'supervisor_assignment_id']) as $link) {
            if (! isset($this->assignments[$link->assignment_id], $this->assignments[$link->supervisor_assignment_id])) {
                continue;
            }
            $this->children[$link->supervisor_assignment_id][] = $link->assignment_id;
            $this->parents[$link->assignment_id][] = $link->supervisor_assignment_id;
        }
    }
}
