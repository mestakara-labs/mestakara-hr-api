<?php

namespace Database\Seeders;

use App\Models\AttendanceLocation;
use App\Models\Shift;
use App\Models\WorkGroup;
use App\Models\WorkPattern;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * HAPUS DATA UJI APLIKASI MOBILE (pasangan MobileDemoSeeder). KHUSUS DEV.
 *
 *   php artisan db:seed --class=MobileDemoCleanupSeeder
 *
 * Yang dihapus untuk karyawan anggota regu uji: absen mobile (+ tinjauan), curhat (bernama; curhat anonim sejak regu uji
 * dibuat juga dihapus karena tidak bisa ditelusuri), hari absensi bersumber mobile / atasan / hasil verifikasi pengajuan,
 * lembur bersumber mobile, pengajuan (+ lampiran), relasi atasan uji, akun uji (+ perangkat, token, notifikasi, riwayat).
 * Lalu regu, jadwal, lokasi, pola, dan shift uji. Data karyawan sendiri TIDAK diubah.
 */
class MobileDemoCleanupSeeder extends Seeder
{
    public function run(): void
    {
        $employeeIds = MobileDemoSeeder::demoEmployeeIds();
        $userIds = MobileDemoSeeder::demoUserIds();
        $groups = WorkGroup::query()->where('name', 'like', MobileDemoSeeder::PREFIX.'%')->get();
        $since = $groups->min('created_at');

        AuditLogger::withoutAuditing(fn () => DB::transaction(function () use ($employeeIds, $userIds, $groups, $since) {
            if ($employeeIds !== []) {
                $requestIds = DB::table('self_service_requests')->whereIn('employee_id', $employeeIds)->pluck('id');
                $fileIds = DB::table('self_service_request_files')->whereIn('self_service_request_id', $requestIds)->pluck('file_id');
                DB::table('self_service_request_files')->whereIn('self_service_request_id', $requestIds)->delete();
                DB::table('self_service_requests')->whereIn('id', $requestIds)->delete();
                DB::table('files')->whereIn('id', $fileIds)->delete();

                DB::table('wellbeing_notes')->whereIn('employee_id', $employeeIds)->delete();
                if ($since !== null) {
                    DB::table('wellbeing_notes')->whereNull('employee_id')->where('received_date', '>=', substr((string) $since, 0, 10))->delete();
                }
                DB::table('attendance_events')->whereIn('employee_id', $employeeIds)->delete();
                DB::table('attendance_days')->whereIn('employee_id', $employeeIds)
                    ->where(fn ($query) => $query->whereIn('source', ['mobile', 'supervisor'])->orWhere('notes', 'like', '%(PGJ-%'))
                    ->delete();
                DB::table('overtime_entries')->whereIn('employee_id', $employeeIds)->where('source', 'mobile')->delete();

                $assignmentIds = DB::table('position_assignments')->whereIn('employee_id', $employeeIds)->pluck('id');
                DB::table('assignment_supervisors')
                    ->whereIn('assignment_id', $assignmentIds)
                    ->whereIn('supervisor_assignment_id', $assignmentIds)
                    ->delete();
            }

            if ($userIds !== []) {
                DB::table('attendance_events')->whereIn('recorded_by', $userIds)->delete();
                DB::table('personal_access_tokens')->where('tokenable_type', 'App\\Models\\User')->whereIn('tokenable_id', $userIds)->delete();
                DB::table('users')->whereIn('id', $userIds)->delete();
            }

            foreach ($groups as $group) {
                $periodIds = DB::table('schedule_periods')->where('work_group_id', $group->id)->pluck('id');
                DB::table('schedules')->whereIn('schedule_period_id', $periodIds)->delete();
                DB::table('schedule_periods')->whereIn('id', $periodIds)->delete();
                DB::table('work_group_locations')->where('work_group_id', $group->id)->delete();
                DB::table('work_group_members')->where('work_group_id', $group->id)->delete();
                DB::table('work_groups')->where('id', $group->id)->delete();
            }

            AttendanceLocation::query()->where('name', 'like', MobileDemoSeeder::PREFIX.'%')->get()->each->delete();
            $patternIds = WorkPattern::query()->where('name', 'like', MobileDemoSeeder::PREFIX.'%')->pluck('id');
            DB::table('pattern_slot_days')->whereIn('pattern_slot_id', DB::table('pattern_slots')->whereIn('work_pattern_id', $patternIds)->select('id'))->delete();
            DB::table('pattern_slots')->whereIn('work_pattern_id', $patternIds)->delete();
            DB::table('work_patterns')->whereIn('id', $patternIds)->delete();
            Shift::query()->where('name', 'like', MobileDemoSeeder::PREFIX.'%')->get()->each->delete();
        }));

        $this->command?->info('Data uji aplikasi mobile dihapus ('.count($employeeIds).' karyawan anggota, '.count($userIds).' akun uji).');
    }
}
