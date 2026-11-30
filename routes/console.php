<?php

/*
|--------------------------------------------------------------------------
| PERINTAH ARTISAN & JADWAL HARIAN
|--------------------------------------------------------------------------
|
| Jadwal di bawah dijalankan oleh scheduler Laravel. Di server, cukup pasang satu cron:
|
|   * * * * * cd /path/ke/api && php artisan schedule:run >> /dev/null 2>&1
|
| Lihat daftar jadwal dengan: php artisan schedule:list
|
*/

use App\Services\EmployeeStatusService;
use App\Services\Payroll\PdfRenderer;
use App\Services\Schedule\SchedulePeriodService;
use App\Services\SelfService\SelfServiceService;
use App\Services\Wellbeing\WellbeingService;
use App\Support\DataPeriod;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
 * Perbarui status kepegawaian semua karyawan (Belum Aktif / Aktif / Nonaktif) dan akun loginnya,
 * untuk usulan Penambahan / Penonaktifan yang TMT-nya baru tiba hari ini.
 */
Artisan::command('hr:refresh-employee-status', function (EmployeeStatusService $statusService) {
    $changed = $statusService->refreshAll();
    $this->info("Status kepegawaian diperbarui. {$changed} karyawan berubah status.");
})->purpose('Perbarui status kepegawaian karyawan dari riwayat Penambahan & Penonaktifan');

Schedule::command('hr:refresh-employee-status')->dailyAt('00:05')->timezone(DataPeriod::TIMEZONE)->withoutOverlapping();

// Worker antrean (push FCM aplikasi mobile) untuk shared hosting tanpa Supervisor: tiap menit memproses antrean sampai
// kosong lalu berhenti (maks. 50 detik), jadi push bisa tertunda ± 1 menit. Gagal 3 kali = tercatat di failed_jobs.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping();

/*
 * Buat jadwal kerja Draf BULAN DEPAN untuk semua regu yang belum punya (dibuat oleh "Sistem").
 * Admin SDM lalu memeriksa, mengubah sel bila perlu, dan menerbitkannya.
 */
Artisan::command('hr:generate-schedules', function (SchedulePeriodService $periodService) {
    $created = $periodService->generateNextMonth();
    $this->info("{$created} jadwal Draf bulan depan dibuat.");
})->purpose('Buat jadwal kerja Draf bulan depan untuk semua regu kerja');

Schedule::command('hr:generate-schedules')->monthlyOn(20, '01:00')->withoutOverlapping();

/*
 * Ubah SATU file HTML menjadi PDF (dompdf). Dijalankan PdfRenderer sebagai proses terpisah supaya bagian-bagian PDF
 * ekspor yang besar dirender bersamaan (lihat config hr.pdf_processes); tidak untuk dipanggil manual.
 */
Artisan::command('hr:render-pdf {html : File HTML sumber} {output : File PDF hasil} {orientation=portrait} {paper=A4}', function (PdfRenderer $pdf) {
    $html = file_get_contents($this->argument('html'));
    if ($html === false) {
        $this->error('File HTML tidak bisa dibaca: '.$this->argument('html'));

        return 1;
    }
    file_put_contents($this->argument('output'), $pdf->render($html, $this->argument('orientation'), $this->argument('paper')));

    return 0;
})->purpose('Render satu file HTML menjadi PDF (proses render paralel ekspor PDF)');

/*
 * Laporan pindah data "satu karyawan, satu objek penempatan" (migrasi 2026_11_17_000101) dalam bentuk CSV:
 * baris yang dulu punya beberapa objek, objek yang dipertahankan, dan objek yang dibuang. Untuk diperiksa Admin SDM.
 *
 *   php artisan hr:placement-migration-report                       cetak ke layar
 *   php artisan hr:placement-migration-report --output=laporan.csv  simpan ke file
 */
Artisan::command('hr:placement-migration-report {--output= : File CSV tujuan (kosong = cetak ke layar)}', function () {
    $sourceLabels = [
        'position_assignments' => 'Jabatan Karyawan',
        'transfer_items' => 'Usulan Mutasi',
        'employee_activation_items' => 'Usulan Penambahan',
    ];
    $logs = DB::table('placement_migration_logs')
        ->leftJoin('employees', 'employees.id', '=', 'placement_migration_logs.employee_id')
        ->leftJoin('position_assignments', function ($join) {
            $join->on('position_assignments.id', '=', 'placement_migration_logs.row_id')
                ->where('placement_migration_logs.source_table', 'position_assignments');
        })
        ->leftJoin('positions', 'positions.id', '=', 'position_assignments.position_id')
        ->orderBy('employees.name')
        ->get([
            'placement_migration_logs.*', 'employees.registration_number', 'employees.name as employee_name',
            'positions.title as position_title', 'position_assignments.assignment_status',
        ]);

    $output = $this->option('output') ?: 'php://output';
    $file = fopen($output, 'w');
    fputcsv($file, ['Data', 'No. Registrasi', 'Nama Karyawan', 'Jabatan', 'Status Jabatan', 'Objek Dipertahankan', 'Objek Dibuang', 'ID Baris']);
    foreach ($logs as $log) {
        fputcsv($file, [
            $sourceLabels[$log->source_table] ?? $log->source_table, $log->registration_number, $log->employee_name,
            $log->position_title, $log->assignment_status, $log->kept_object_name, $log->dropped_object_names, $log->row_id,
        ]);
    }
    fclose($file);

    if ($output !== 'php://output') {
        $this->info("{$logs->count()} baris ditulis ke {$output}.");
    }

    return 0;
})->purpose('Cetak laporan CSV objek penempatan yang dibuang saat pindah ke satu objek per karyawan');

/*
 * Anonimkan curhat (Mood & Curhat) yang berumur lebih dari 1 tahun: tautan ke karyawan, absen, dan penanggung jawab
 * dihapus; isi tetap disimpan untuk statistik (keputusan pemilik 18 Nov 2026).
 */
Artisan::command('hr:anonymize-wellbeing-notes', function (WellbeingService $wellbeing) {
    $count = $wellbeing->anonymizeExpired();
    $this->info("{$count} curhat dianonimkan.");
})->purpose('Anonimkan curhat yang berumur lebih dari 1 tahun');

Schedule::command('hr:anonymize-wellbeing-notes')->dailyAt('01:30')->withoutOverlapping();

/*
 * Pengingat atasan: pengajuan layanan mandiri yang belum diputuskan setelah n hari (Aturan Pengajuan,
 * supervisor_reminder_days) dikirimi notifikasi aplikasi, satu kali per pengajuan.
 */
Artisan::command('hr:remind-supervisors', function (SelfServiceService $selfService) {
    $count = $selfService->remindSupervisors();
    $this->info("{$count} pengingat dikirim ke atasan.");
})->purpose('Ingatkan atasan yang belum memutuskan pengajuan layanan mandiri');

Schedule::command('hr:remind-supervisors')->dailyAt('07:00')->withoutOverlapping();
