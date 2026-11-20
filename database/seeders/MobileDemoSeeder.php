<?php

namespace Database\Seeders;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\PatternSlot;
use App\Models\PatternSlotDay;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\Shift;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\WorkGroup;
use App\Models\WorkPattern;
use App\Services\Audit\AuditLogger;
use App\Services\Mobile\MobileAccountService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * DATA UJI APLIKASI MOBILE — KHUSUS LINGKUNGAN DEV. TIDAK dipanggil DatabaseSeeder.
 *
 *   php artisan db:seed --class=MobileDemoSeeder          buat data uji
 *   php artisan db:seed --class=MobileDemoCleanupSeeder   hapus semua data uji (termasuk absen/pengajuan yang dibuat saat uji)
 *
 * Isi:
 *   - Shift "Demo Mobile Pagi" 07:00–17:00 dengan jendela absen lebar (masuk dibuka 04:00, pulang ditutup 23:00) supaya
 *     emulator bisa diuji hampir sepanjang hari; pola kerja "Demo Mobile" (1 slot, setiap hari).
 *   - Regu "Demo Mobile Regu Petik" di sub unit Gunung Mas: 4 karyawan Casual aktif yang sudah ada. Anggota pertama dijadikan
 *     ATASAN tiga anggota lain (relasi jabatan), sehingga bisa absen sendiri, mengabsenkan bawahan, dan menyetujui pengajuan.
 *   - Jadwal setiap hari dari tanggal seeder dijalankan sampai 31 Desember 2026 (status Draf).
 *   - Lokasi absen "Demo Mobile Kebun Blok A" (radius 2000 m) di titik GPS palsu aplikasi (USE_FAKE_GPS: -6.77125, 107.61072).
 *   - Akun mobile "uji.atasan" (atasan) dan "uji.casual" (bawahan). Kata sandi ACAK, hanya dicetak ke layar (tidak disimpan
 *     di file mana pun).
 *
 * Tidak dicatat di log audit. Semua data diberi nama berawalan "Demo Mobile" / username "uji." supaya bisa dihapus bersih.
 */
class MobileDemoSeeder extends Seeder
{
    public const PREFIX = 'Demo Mobile';

    public const SUB_UNIT_NAME = 'Gunung Mas';

    public const USERNAMES = ['uji.atasan', 'uji.casual'];

    public const LAST_DATE = '2026-12-31';

    public function run(): void
    {
        if (WorkGroup::query()->where('name', 'like', self::PREFIX.'%')->exists()) {
            throw new RuntimeException('Data uji sudah ada. Jalankan MobileDemoCleanupSeeder dulu bila ingin membuat ulang.');
        }

        $subUnit = SubUnit::query()->where('name', self::SUB_UNIT_NAME)->firstOrFail();
        $members = $this->pickMembers($subUnit);
        if ($members->count() < 4) {
            throw new RuntimeException('Butuh 4 karyawan Casual aktif tanpa akun di sub unit '.self::SUB_UNIT_NAME.'.');
        }

        $passwords = AuditLogger::withoutAuditing(fn () => DB::transaction(fn () => $this->seed($subUnit, $members)));

        $this->command?->info('Data uji aplikasi mobile dibuat. Akun (kata sandi hanya ditampilkan sekarang):');
        foreach ($passwords as $line) {
            $this->command?->line("  {$line}");
        }
    }

    /** @return Collection<int, Employee> */
    private function pickMembers(SubUnit $subUnit)
    {
        $today = Carbon::today()->toDateString();

        return Employee::query()
            ->where('employment_status', EmploymentStatus::Casual->value)
            ->where('active_status', EmployeeActiveStatus::Active->value)
            ->whereDoesntHave('user')
            ->whereHas('assignments', fn ($assignments) => $assignments
                ->where('sub_unit_id', $subUnit->id)
                ->whereDate('start_date', '<=', $today)
                ->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $today)))
            ->whereDoesntHave('workGroupMemberships', fn ($members) => $members->whereNull('end_date'))
            ->orderBy('name')
            ->limit(4)
            ->get();
    }

    /** @return list<string> */
    private function seed(SubUnit $subUnit, $members): array
    {
        $shift = Shift::query()->create([
            'code' => 'DM', 'name' => self::PREFIX.' Pagi', 'start_time' => '07:00', 'end_time' => '17:00', 'break_minutes' => 60,
            'late_tolerance_minutes' => 10, 'checkin_window_before_minutes' => 180, 'checkout_window_after_minutes' => 360,
            'color' => '#1BAA4E', 'description' => 'Data uji aplikasi mobile (dev).',
        ]);
        $pattern = WorkPattern::query()->create(['name' => self::PREFIX, 'cycle_days' => 1, 'description' => 'Data uji aplikasi mobile (dev).']);
        $slot = PatternSlot::query()->create(['work_pattern_id' => $pattern->id, 'code' => 'A', 'name' => 'Pagi', 'sort_order' => 1, 'rotates' => false]);
        PatternSlotDay::query()->create(['pattern_slot_id' => $slot->id, 'day_index' => 1, 'shift_id' => $shift->id]);

        $location = AttendanceLocation::query()->create([
            'name' => self::PREFIX.' Kebun Blok A', 'sub_unit_id' => $subUnit->id, 'latitude' => -6.77125, 'longitude' => 107.61072,
            'radius_m' => 2000, 'is_active' => true, 'notes' => 'Titik GPS palsu aplikasi (USE_FAKE_GPS). Data uji dev.',
        ]);

        $start = Carbon::today();
        $group = WorkGroup::query()->create([
            'name' => self::PREFIX.' Regu Petik', 'sub_unit_id' => $subUnit->id, 'work_pattern_id' => $pattern->id,
            'leader_employee_id' => $members->first()->id, 'rotation_mode' => 'Tetap', 'rotate_every_days' => 7,
            'anchor_date' => $start->toDateString(), 'description' => 'Data uji aplikasi mobile (dev).',
        ]);
        $group->locations()->attach($location->id);

        foreach ($members as $employee) {
            $member = $group->members()->create(['employee_id' => $employee->id, 'start_slot_id' => $slot->id, 'start_date' => $start->toDateString()]);
            for ($day = $start->copy(); $day->lessThanOrEqualTo(Carbon::parse(self::LAST_DATE)); $day->addDay()) {
                $period = SchedulePeriod::query()->firstOrCreate(
                    ['work_group_id' => $group->id, 'month' => $day->format('Y-m')],
                    ['sub_unit_id' => $subUnit->id, 'status' => 'Draf', 'generated_at' => now()],
                );
                Schedule::query()->create([
                    'schedule_period_id' => $period->id, 'work_group_member_id' => $member->id, 'employee_id' => $employee->id,
                    'work_date' => $day->toDateString(), 'shift_id' => $shift->id,
                    'planned_start' => $day->toDateString().' 07:00:00', 'planned_end' => $day->toDateString().' 17:00:00',
                    'slot_code' => 'A', 'generated_shift_id' => $shift->id, 'source' => 'Generator',
                ]);
            }
        }

        // Anggota pertama = atasan tiga anggota lain (penugasan berjalan di Gunung Mas).
        $supervisor = $members->first();
        $supervisorAssignment = $this->assignmentIn($supervisor, $subUnit);
        foreach ($members->slice(1) as $employee) {
            DB::table('assignment_supervisors')->insertOrIgnore([
                'assignment_id' => $this->assignmentIn($employee, $subUnit),
                'supervisor_assignment_id' => $supervisorAssignment,
            ]);
        }

        $accounts = app(MobileAccountService::class);
        $lines = [];
        foreach ([[$supervisor, self::USERNAMES[0], 'atasan'], [$members->get(1), self::USERNAMES[1], 'bawahan']] as [$employee, $username, $role]) {
            $password = MobileAccountService::randomPassword();
            $accounts->create($employee, $username, $password);
            $lines[] = "{$username} / {$password}  ({$role}: {$employee->name})";
        }
        $lines[] = 'Anggota regu lain (bawahan, tanpa akun): '.$members->slice(2)->pluck('name')->implode(', ');

        return $lines;
    }

    private function assignmentIn(Employee $employee, SubUnit $subUnit): string
    {
        $today = Carbon::today()->toDateString();

        return $employee->assignments()
            ->where('sub_unit_id', $subUnit->id)
            ->whereDate('start_date', '<=', $today)
            ->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
            ->orderBy('start_date')
            ->value('id');
    }

    /** @return list<string> id karyawan anggota regu uji (dipakai MobileDemoCleanupSeeder). */
    public static function demoEmployeeIds(): array
    {
        return DB::table('work_group_members')
            ->whereIn('work_group_id', WorkGroup::query()->where('name', 'like', self::PREFIX.'%')->select('id'))
            ->distinct()
            ->pluck('employee_id')
            ->all();
    }

    /** @return list<string> */
    public static function demoUserIds(): array
    {
        return User::query()->whereIn('username', self::USERNAMES)->pluck('id')->all();
    }
}
