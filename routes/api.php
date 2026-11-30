<?php

/*
|--------------------------------------------------------------------------
| DAFTAR ROUTE API — HR Dashboard Mestakara
|--------------------------------------------------------------------------
|
| Semua alamat di file ini otomatis diawali /api/v1 (lihat bootstrap/app.php).
| Route dikelompokkan per modul, urutannya sama dengan menu di front end.
|
| Cara menambah endpoint baru:
|   1. Buat controller di app/Http/Controllers/Api/V1/<Modul>/
|   2. Daftarkan route-nya di kelompok modul yang sesuai di bawah ini.
|   3. Cek dengan: php artisan route:list --path=api
|
*/

use App\Http\Controllers\Api\V1\Account\ManagedEmployeeController;
use App\Http\Controllers\Api\V1\Account\UserController;
use App\Http\Controllers\Api\V1\Activation\EmployeeActivationController;
use App\Http\Controllers\Api\V1\Assignment\PositionAssignmentController;
use App\Http\Controllers\Api\V1\Assignment\SupervisorController;
use App\Http\Controllers\Api\V1\Attendance\AttendanceImportController;
use App\Http\Controllers\Api\V1\Attendance\AttendanceRecordController;
use App\Http\Controllers\Api\V1\Attendance\AttendanceSummaryController;
use App\Http\Controllers\Api\V1\Attendance\EmployeeAttendanceController;
use App\Http\Controllers\Api\V1\Attendance\FingerprintConversionController;
use App\Http\Controllers\Api\V1\Attendance\FingerprintConversionSettingController;
use App\Http\Controllers\Api\V1\Attendance\FlaggedAttendanceController;
use App\Http\Controllers\Api\V1\Attendance\MachineIdMappingController;
use App\Http\Controllers\Api\V1\Attendance\ManualAttendanceController;
use App\Http\Controllers\Api\V1\Attendance\OvertimeDwController;
use App\Http\Controllers\Api\V1\Attendance\OvertimeEntryController;
use App\Http\Controllers\Api\V1\Audit\AuditLogController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Dashboard\AnalyticsController;
use App\Http\Controllers\Api\V1\Dashboard\DashboardController;
use App\Http\Controllers\Api\V1\Employee\EmployeeController;
use App\Http\Controllers\Api\V1\Employee\EmployeeExportController;
use App\Http\Controllers\Api\V1\Employee\EmployeeFileController;
use App\Http\Controllers\Api\V1\Employee\EmployeeHistoryController;
use App\Http\Controllers\Api\V1\Employee\EmployeeStatusHistoryController;
use App\Http\Controllers\Api\V1\Location\AttendanceLocationController;
use App\Http\Controllers\Api\V1\Mobile\MobileAdminController;
use App\Http\Controllers\Api\V1\Mobile\MobileApprovalController;
use App\Http\Controllers\Api\V1\Mobile\MobileAttendanceController;
use App\Http\Controllers\Api\V1\Mobile\MobileAuthController;
use App\Http\Controllers\Api\V1\Mobile\MobileLeaveController;
use App\Http\Controllers\Api\V1\Mobile\MobileOrganizationController;
use App\Http\Controllers\Api\V1\Mobile\MobileOvertimeController;
use App\Http\Controllers\Api\V1\Mobile\MobilePayslipController;
use App\Http\Controllers\Api\V1\Mobile\MobileProfileController;
use App\Http\Controllers\Api\V1\Mobile\MobilePushTokenController;
use App\Http\Controllers\Api\V1\MobileAccount\MobileAccountController;
use App\Http\Controllers\Api\V1\Organization\DivisionController;
use App\Http\Controllers\Api\V1\Organization\OrganizationController;
use App\Http\Controllers\Api\V1\Organization\PlacementCategoryController;
use App\Http\Controllers\Api\V1\Organization\PlacementObjectController;
use App\Http\Controllers\Api\V1\Organization\PositionController;
use App\Http\Controllers\Api\V1\Organization\SubUnitController;
use App\Http\Controllers\Api\V1\Payroll\CostCenterController;
use App\Http\Controllers\Api\V1\Payroll\EmployeeBankAccountController;
use App\Http\Controllers\Api\V1\Payroll\EmployeeCostCenterController;
use App\Http\Controllers\Api\V1\Payroll\EmployeeWageSchemeController;
use App\Http\Controllers\Api\V1\Payroll\OvertimeSettingController;
use App\Http\Controllers\Api\V1\Payroll\PayrollController;
use App\Http\Controllers\Api\V1\Payroll\PayrollDeductionController;
use App\Http\Controllers\Api\V1\Payroll\PayrollExportController;
use App\Http\Controllers\Api\V1\Payroll\PayrollGroupController;
use App\Http\Controllers\Api\V1\Payroll\SignatureSettingController;
use App\Http\Controllers\Api\V1\Payroll\WageSchemeController;
use App\Http\Controllers\Api\V1\Payroll\WageSchemeImportController;
use App\Http\Controllers\Api\V1\Payroll\WageSchemeTemplateController;
use App\Http\Controllers\Api\V1\Schedule\HolidayController;
use App\Http\Controllers\Api\V1\Schedule\ScheduleController;
use App\Http\Controllers\Api\V1\Schedule\SchedulePeriodController;
use App\Http\Controllers\Api\V1\Schedule\ShiftController;
use App\Http\Controllers\Api\V1\Schedule\WorkGroupController;
use App\Http\Controllers\Api\V1\Schedule\WorkPatternController;
use App\Http\Controllers\Api\V1\SelfService\LeaveRecapController;
use App\Http\Controllers\Api\V1\SelfService\LeaveTypeController;
use App\Http\Controllers\Api\V1\SelfService\OvertimeRecapController;
use App\Http\Controllers\Api\V1\SelfService\OvertimeRequestController;
use App\Http\Controllers\Api\V1\SelfService\PayslipController;
use App\Http\Controllers\Api\V1\SelfService\SelfServiceRequestController;
use App\Http\Controllers\Api\V1\SelfService\SelfServiceSettingController;
use App\Http\Controllers\Api\V1\Termination\EmployeeTerminationController;
use App\Http\Controllers\Api\V1\Transfer\TransferController;
use App\Http\Controllers\Api\V1\Transfer\TransferDocumentController;
use App\Http\Controllers\Api\V1\Transfer\TransferStatusController;
use App\Http\Controllers\Api\V1\Wellbeing\WellbeingController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------------------
// Login (tanpa token)
// ---------------------------------------------------------------------------
Route::post('/login', [AuthController::class, 'login']);

// ---------------------------------------------------------------------------
// Semua route di bawah ini WAJIB login (header Authorization: Bearer <token>)
// ---------------------------------------------------------------------------
Route::middleware(['auth:sanctum', 'web-account'])->group(function () {

    // --- Akun login (semua peran) ------------------------------------------
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    /*
     * HAK AKSES: setiap route di bawah ini dijaga middleware "can:<ability>" (daftar ability: App\Enums\Ability,
     * matriks peran: UserRole::abilities()). Tanpa ability = 403 "Anda tidak memiliki akses ke data ini.".
     * Route baru WAJIB diberi "can:" (diperiksa tests/Feature/Auth/RouteAbilityTest).
     *
     * "sub-unit" = Admin Sub Unit hanya boleh membuka data sub unitnya (403), lihat App\Http\Middleware\EnsureSubUnitAccess.
     *
     * Data master: membaca (index, show) cukup master.lihat, menulis (store, update, destroy) butuh master.kelola.
     */
    $masterResource = fn (string $name, string $controller) => Route::apiResource($name, $controller)
        ->middlewareFor(['index', 'show'], 'can:master.lihat')
        ->middlewareFor(['store', 'update', 'destroy'], 'can:master.kelola');

    // --- Dashboard & Analitik --------------------------------------------------
    Route::middleware('can:dashboard.lihat')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/dashboard/filter-options', [DashboardController::class, 'filterOptions']);
        Route::get('/dashboard/widgets/{key}', [DashboardController::class, 'widget']);
    });
    // Ringkasan aplikasi mobile: absen-bertanda.tinjau ATAU akun-mobile.lihat (diperiksa di controller;
    // "can:dashboard.lihat" di sini hanya pagar dasar, kedua peran saat ini memilikinya).
    Route::get('/dashboard/mobile-summary', [DashboardController::class, 'mobileSummary'])->middleware('can:dashboard.lihat');
    Route::middleware('can:analitik.lihat')->group(function () {
        Route::get('/analytics', [AnalyticsController::class, 'index']);
        Route::get('/analytics/export', [AnalyticsController::class, 'export']);
    });

    // --- Organisasi & Jabatan (master) ----------------------------------------
    // apiResource = 5 route: GET daftar, POST tambah, GET detail, PUT ubah, DELETE hapus.
    Route::get('/organization', OrganizationController::class)->middleware('can:master.lihat');
    $masterResource('divisions', DivisionController::class);
    $masterResource('sub-units', SubUnitController::class);
    $masterResource('placement-categories', PlacementCategoryController::class);
    $masterResource('placement-objects', PlacementObjectController::class);
    $masterResource('positions', PositionController::class);

    // --- Kepegawaian ---------------------------------------------------------
    // /export didaftarkan SEBELUM apiResource supaya "export" tidak dianggap id karyawan.
    // Tambah & hapus karyawan menyangkut data penting (status kepegawaian, NIK), jadi butuh karyawan.ubah-data-penting.
    Route::middleware(['can:karyawan.lihat', 'sub-unit'])->group(function () {
        Route::get('/employees/export', EmployeeExportController::class);
        Route::get('/employees/{employee}/files', EmployeeFileController::class);
        Route::get('/employees/{employee}/status-history', EmployeeStatusHistoryController::class);
    });
    // Riwayat absensi & upah per karyawan (desain v2 Bagian F). /trend didaftarkan SEBELUM /{period}.
    Route::middleware(['can:rekap-hadir.lihat', 'sub-unit'])->group(function () {
        Route::get('/employees/{employee}/attendance-calendar', [EmployeeHistoryController::class, 'calendar']);
        Route::get('/employees/{employee}/attendance-records', [EmployeeHistoryController::class, 'records']);
        Route::get('/employees/{employee}/attendance-records/export', [EmployeeHistoryController::class, 'exportRecords']);
        Route::get('/employees/{employee}/attendance-records/{date}', [EmployeeHistoryController::class, 'day']);
    });
    Route::middleware(['can:karyawan.lihat', 'sub-unit'])->group(function () {
        Route::get('/employees/{employee}/payroll-history', [EmployeeHistoryController::class, 'payroll']);
        Route::get('/employees/{employee}/payroll-history/export', [EmployeeHistoryController::class, 'payrollExport'])->middleware('can:upah.kelola');
        Route::get('/employees/{employee}/payroll-history/trend', [EmployeeHistoryController::class, 'trend']);
        Route::get('/employees/{employee}/payroll-history/{period}', [EmployeeHistoryController::class, 'period']);
    });
    Route::apiResource('employees', EmployeeController::class)
        ->middleware('sub-unit')
        ->middlewareFor(['index', 'show'], 'can:karyawan.lihat')
        ->middlewareFor('update', 'can:karyawan.ubah-data-diri')
        ->middlewareFor(['store', 'destroy'], 'can:karyawan.ubah-data-penting');

    // Desain v2 Bagian M: alamat mengikuti nama fitur. Nama parameter rute tetap nama lama supaya controller & FormRequest sama.

    // --- Penambahan Karyawan ------------------------------
    Route::middleware('can:penambahan.kelola')->group(function () {
        Route::apiResource('employee-additions', EmployeeActivationController::class)->parameters(['employee-additions' => 'employee_activation']);
        Route::post('/employee-additions/{employee_activation}/documents', [EmployeeActivationController::class, 'saveDocument']);
        Route::post('/employee-additions/{employee_activation}/cancel', [EmployeeActivationController::class, 'cancel']);
        Route::get('/employee-additions/{employee_activation}/files', [EmployeeActivationController::class, 'file']);
    });

    // --- Penonaktifan Karyawan ---------------------------
    // /preview didaftarkan SEBELUM apiResource supaya "preview" tidak dianggap id usulan.
    Route::middleware('can:penonaktifan.kelola')->group(function () {
        Route::post('/employee-deactivations/preview', [EmployeeTerminationController::class, 'preview']);
        Route::apiResource('employee-deactivations', EmployeeTerminationController::class)->parameters(['employee-deactivations' => 'employee_termination']);
        Route::post('/employee-deactivations/{employee_termination}/documents', [EmployeeTerminationController::class, 'saveDocument']);
        Route::post('/employee-deactivations/{employee_termination}/cancel', [EmployeeTerminationController::class, 'cancel']);
        Route::get('/employee-deactivations/{employee_termination}/files', [EmployeeTerminationController::class, 'file']);
    });

    // --- Shift & Jadwal ------------------------------------------------------------
    // Shift, hari libur, dan pola kerja adalah data master.
    $masterResource('shifts', ShiftController::class);
    $masterResource('holidays', HolidayController::class);
    $masterResource('work-patterns', WorkPatternController::class);

    Route::middleware(['can:regu.kelola', 'sub-unit'])->group(function () {
        Route::apiResource('work-groups', WorkGroupController::class);
        Route::get('/work-groups/{work_group}/members', [WorkGroupController::class, 'members']);
        Route::put('/work-groups/{work_group}/members/{member}', [WorkGroupController::class, 'endMember'])->scopeBindings();
        Route::get('/work-groups/{work_group}/projection', [WorkGroupController::class, 'projection']);
    });

    Route::middleware(['can:jadwal.kelola', 'sub-unit'])->group(function () {
        Route::apiResource('schedule-periods', SchedulePeriodController::class)->except('update');
        Route::post('/schedule-periods/{schedule_period}/publish', [SchedulePeriodController::class, 'publish']);
        Route::post('/schedule-periods/{schedule_period}/lock', [SchedulePeriodController::class, 'lock']);
        Route::post('/schedule-periods/{schedule_period}/regenerate/preview', [SchedulePeriodController::class, 'regeneratePreview']);
        Route::post('/schedule-periods/{schedule_period}/regenerate', [SchedulePeriodController::class, 'regenerate']);
        Route::put('/schedules/{schedule}', [ScheduleController::class, 'update']);
        Route::get('/schedules/{schedule}/changes', [ScheduleController::class, 'changes']);
    });

    // --- Jabatan Karyawan (penugasan; hanya dibaca + ubah atasan) -------------
    // Membaca penugasan cukup karyawan.lihat; mengubah atasan butuh jabatan-karyawan.kelola.
    Route::middleware(['can:karyawan.lihat', 'sub-unit'])->group(function () {
        Route::get('/employee-positions', [PositionAssignmentController::class, 'index']);
        Route::get('/employee-positions/{positionAssignment}', [PositionAssignmentController::class, 'show']);
        Route::get('/employee-positions/{positionAssignment}/decree-file', [PositionAssignmentController::class, 'decreeFile']);
        Route::get('/employee-positions/{positionAssignment}/supervisor-history', [SupervisorController::class, 'history']);
    });
    Route::post('/employee-positions/supervisors', [SupervisorController::class, 'update'])->middleware('can:jabatan-karyawan.kelola');

    // --- Mutasi & Penempatan ------------------------------------------
    // /preview didaftarkan SEBELUM apiResource supaya "preview" tidak dianggap id usulan.
    Route::middleware('can:mutasi.kelola')->group(function () {
        Route::post('/employee-transfers/preview', [TransferController::class, 'preview']);
        Route::apiResource('employee-transfers', TransferController::class)->parameters(['employee-transfers' => 'transfer']);
        Route::post('/employee-transfers/{transfer}/activate', [TransferStatusController::class, 'activate']);
        Route::post('/employee-transfers/{transfer}/cancel', [TransferStatusController::class, 'cancel']);
        Route::post('/employee-transfers/{transfer}/basis-document', [TransferDocumentController::class, 'saveBasisDocument']);
        Route::post('/employee-transfers/{transfer}/items/{item}/excerpt', [TransferDocumentController::class, 'uploadExcerpt'])->scopeBindings();
        Route::get('/employee-transfers/{transfer}/documents', [TransferDocumentController::class, 'show']);
    });

    // --- Data Dasar Upah (Casual & Daily Worker) -----------------------------------
    // Riwayat (rekening, cost center, skema upah) hanya bisa DITAMBAH, tidak diubah/dihapus.
    // Membaca riwayat karyawan cukup karyawan.lihat; rekening bank = data penting karyawan.
    Route::middleware(['can:karyawan.lihat', 'sub-unit'])->group(function () {
        Route::get('/employees/{employee}/bank-accounts', [EmployeeBankAccountController::class, 'index']);
        Route::get('/employees/{employee}/cost-centers', [EmployeeCostCenterController::class, 'index']);
        Route::get('/employees/{employee}/wage-schemes', [EmployeeWageSchemeController::class, 'index']);
    });
    Route::post('/employees/{employee}/bank-accounts', [EmployeeBankAccountController::class, 'store'])->middleware('can:karyawan.ubah-data-penting');

    Route::middleware('can:upah.kelola')->group(function () {
        Route::apiResource('cost-centers', CostCenterController::class);
        Route::apiResource('payroll-groups', PayrollGroupController::class);
        Route::post('/employees/{employee}/cost-centers', [EmployeeCostCenterController::class, 'store']);
        Route::post('/employees/{employee}/wage-schemes', [EmployeeWageSchemeController::class, 'store']);
        Route::get('/wage-schemes', [WageSchemeController::class, 'index']);
        Route::post('/wage-schemes/bulk', [WageSchemeController::class, 'bulk']);
        Route::get('/wage-schemes/template', WageSchemeTemplateController::class);
        Route::post('/wage-schemes/import/preview', [WageSchemeImportController::class, 'preview']);
        Route::post('/wage-schemes/import', [WageSchemeImportController::class, 'store']);
    });

    // Pengaturan lembur = data master.
    Route::get('/overtime-settings', [OvertimeSettingController::class, 'show'])->middleware('can:master.lihat');
    Route::put('/overtime-settings', [OvertimeSettingController::class, 'update'])->middleware('can:master.kelola');

    // --- Unggah Absensi (Casual & Daily Worker) ----------------------------------------
    // /template & /preview didaftarkan SEBELUM POST /attendance-imports supaya alamatnya jelas.
    Route::middleware('can:absensi.kelola')->group(function () {
        Route::get('/attendance-imports', [AttendanceImportController::class, 'index']);
        Route::get('/attendance-imports/template', [AttendanceImportController::class, 'template']);
        Route::post('/attendance-imports/preview', [AttendanceImportController::class, 'preview']);
        Route::post('/attendance-imports', [AttendanceImportController::class, 'store']);
        Route::get('/attendance-summaries', AttendanceSummaryController::class);
        Route::get('/employees/{employee}/attendance', [EmployeeAttendanceController::class, 'show']);
        Route::put('/employees/{employee}/attendance', [EmployeeAttendanceController::class, 'update']);
    });

    // --- Konversi Finger Print -> Daftar Hadir ------------------------------------------------
    // Pengaturan: dilihat absensi.kelola, diubah hanya Superadmin (master.kelola).
    Route::get('/fingerprint-conversion-settings', [FingerprintConversionSettingController::class, 'show'])->middleware('can:absensi.kelola');
    Route::put('/fingerprint-conversion-settings', [FingerprintConversionSettingController::class, 'update'])->middleware('can:master.kelola');
    // Rute statis (/sample-file, /bulk, /employee-options) didaftarkan SEBELUM /{id}.
    Route::middleware('can:absensi.kelola')->group(function () {
        Route::get('/fingerprint-conversions', [FingerprintConversionController::class, 'index']);
        Route::get('/fingerprint-conversions/sample-file', [FingerprintConversionController::class, 'sampleFile']);
        Route::post('/fingerprint-conversions', [FingerprintConversionController::class, 'store']);
        Route::get('/fingerprint-conversions/{conversion}', [FingerprintConversionController::class, 'show']);
        Route::get('/fingerprint-conversions/{conversion}/matches', [FingerprintConversionController::class, 'matches']);
        Route::get('/fingerprint-conversions/{conversion}/suggestions', [FingerprintConversionController::class, 'suggestions']);
        Route::get('/fingerprint-conversions/{conversion}/preview', [FingerprintConversionController::class, 'preview']);
        Route::post('/fingerprint-conversions/{conversion}/apply', [FingerprintConversionController::class, 'apply']);
        Route::post('/fingerprint-conversions/{conversion}/cancel-apply', [FingerprintConversionController::class, 'cancelApply']);
        Route::get('/fingerprint-conversions/{conversion}/export', [FingerprintConversionController::class, 'export']);
        Route::get('/fingerprint-conversions/{conversion}/original-file', [FingerprintConversionController::class, 'originalFile']);

        Route::get('/machine-id-mappings', [MachineIdMappingController::class, 'index']);
        Route::get('/machine-id-mappings/employee-options', [MachineIdMappingController::class, 'employeeOptions']);
        Route::post('/machine-id-mappings/bulk', [MachineIdMappingController::class, 'bulk']);
        Route::put('/machine-id-mappings/{mapping}', [MachineIdMappingController::class, 'update']);
        Route::delete('/machine-id-mappings/{mapping}', [MachineIdMappingController::class, 'destroy']);
        Route::get('/machine-id-mappings/{mapping}/history', [MachineIdMappingController::class, 'history']);
    });

    // --- Lembur (manual & DW otomatis) ---------------------------------------------------
    Route::middleware('can:lembur.kelola')->group(function () {
        Route::get('/overtime-entries', [OvertimeEntryController::class, 'index']);
        Route::post('/overtime-entries', [OvertimeEntryController::class, 'store']);
        Route::put('/overtime-entries/{overtimeEntry}', [OvertimeEntryController::class, 'update']);
        Route::delete('/overtime-entries/{overtimeEntry}', [OvertimeEntryController::class, 'destroy']);
        Route::get('/overtime-dw/targets', [OvertimeDwController::class, 'targets']);
        Route::post('/overtime-dw/recommendations/preview', [OvertimeDwController::class, 'preview']);
        Route::post('/overtime-dw/recommendations', [OvertimeDwController::class, 'store']);
    });

    // --- Penanda tangan Daftar Upah & SPKL (master) --------------------------------------
    Route::middleware('can:master.lihat')->group(function () {
        Route::get('/signature-settings/general', [SignatureSettingController::class, 'general']);
        Route::get('/signature-settings/payroll-groups', [SignatureSettingController::class, 'payrollGroups']);
        Route::get('/signature-settings/payroll-groups/{payroll_group}', [SignatureSettingController::class, 'payrollGroup']);
        Route::get('/signature-settings/divisions', [SignatureSettingController::class, 'divisions']);
        Route::get('/signature-settings/divisions/{division}', [SignatureSettingController::class, 'division']);
    });
    Route::middleware('can:master.kelola')->group(function () {
        Route::put('/signature-settings/general', [SignatureSettingController::class, 'updateGeneral']);
        Route::put('/signature-settings/payroll-groups/{payroll_group}', [SignatureSettingController::class, 'updatePayrollGroup']);
        Route::put('/signature-settings/divisions/{division}', [SignatureSettingController::class, 'updateDivision']);
    });

    // --- Daftar Upah, potongan, kunci periode & ekspor (Tahap 4) ------------------------------
    Route::middleware('can:upah.kelola')->group(function () {
        Route::get('/payroll', [PayrollController::class, 'index']);
        Route::put('/payroll/deductions', [PayrollDeductionController::class, 'update']);
        Route::post('/payroll/deductions/copy-previous', [PayrollDeductionController::class, 'copyPrevious']);
        // Satu endpoint ekspor: Daftar Upah, Payroll, SPKL (lihat PayrollExportRequest).
        Route::get('/payroll/export', PayrollExportController::class);
    });
    Route::middleware('can:periode.kunci')->group(function () {
        Route::post('/payroll/lock', [PayrollController::class, 'lock']);
        Route::post('/payroll/unlock', [PayrollController::class, 'unlock']);
    });

    // --- Akun login web (menu Manajemen Role) ----------------------------------
    // /employee-options didaftarkan SEBELUM /{user} supaya tidak dianggap id akun.
    Route::middleware('can:akun.kelola')->group(function () {
        Route::get('/admin-accounts/employee-options', [ManagedEmployeeController::class, 'options']);
        Route::get('/admin-accounts/{user}/managed-employees', [ManagedEmployeeController::class, 'show']);
        Route::put('/admin-accounts/{user}/managed-employees', [ManagedEmployeeController::class, 'update']);
        Route::apiResource('admin-accounts', UserController::class)->parameters(['admin-accounts' => 'user']);
        Route::post('/admin-accounts/{user}/activate', [UserController::class, 'activate']);
        Route::post('/admin-accounts/{user}/deactivate', [UserController::class, 'deactivate']);
    });

    // --- Log audit -----------------------------------------------------------------------
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('can:audit.lihat');

    // --- Akun & Perangkat (akun karyawan untuk aplikasi mobile) ------------------------------
    // /summary & /bulk didaftarkan SEBELUM /{user} supaya tidak dianggap id akun.
    Route::middleware('can:akun-mobile.lihat')->group(function () {
        Route::get('/mobile-accounts', [MobileAccountController::class, 'index']);
        Route::get('/mobile-accounts/summary', [MobileAccountController::class, 'summary']);
        Route::get('/mobile-accounts/export', [MobileAccountController::class, 'export']);
    });
    Route::middleware('can:akun-mobile.kelola')->group(function () {
        Route::post('/mobile-accounts', [MobileAccountController::class, 'store']);
        Route::post('/mobile-accounts/bulk', [MobileAccountController::class, 'bulk']);
        Route::put('/mobile-accounts/{user}', [MobileAccountController::class, 'update']);
    });
    Route::get('/mobile-accounts/{user}', [MobileAccountController::class, 'show'])->middleware('can:akun-mobile.lihat');
    Route::middleware('can:akun-mobile.bantu')->group(function () {
        Route::post('/mobile-accounts/{user}/reset-password', [MobileAccountController::class, 'resetPassword']);
        Route::post('/mobile-accounts/{user}/unbind-device', [MobileAccountController::class, 'unbindDevice']);
        Route::post('/mobile-accounts/{user}/revoke-tokens', [MobileAccountController::class, 'revokeTokens']);
    });

    // --- Lokasi Absen (aplikasi mobile) ------------------------------------------------------
    // Daftar boleh dibaca pemilik regu.kelola (untuk memilih lokasi regu); mengelola butuh lokasi-absen.kelola.
    Route::get('/attendance-locations', [AttendanceLocationController::class, 'index'])->middleware('can:regu.kelola');
    Route::middleware('can:lokasi-absen.kelola')->group(function () {
        Route::get('/attendance-locations/summary', [AttendanceLocationController::class, 'summary']);
        Route::post('/attendance-locations', [AttendanceLocationController::class, 'store']);
        Route::get('/attendance-locations/{attendance_location}', [AttendanceLocationController::class, 'show']);
        Route::put('/attendance-locations/{attendance_location}', [AttendanceLocationController::class, 'update']);
        Route::delete('/attendance-locations/{attendance_location}', [AttendanceLocationController::class, 'destroy']);
    });
    Route::get('/work-groups/{work_group}/mobile-stats', [WorkGroupController::class, 'mobileStats'])->middleware(['can:regu.kelola', 'sub-unit']);

    // --- Absen Bertanda (absen mobile luar area / offline / oleh atasan / dinas luar) ------------
    Route::middleware('can:absen-bertanda.tinjau')->group(function () {
        Route::get('/flagged-attendances', [FlaggedAttendanceController::class, 'index']);
        Route::get('/flagged-attendances/summary', [FlaggedAttendanceController::class, 'summary']);
        Route::post('/flagged-attendances/review', [FlaggedAttendanceController::class, 'review']);
        Route::post('/flagged-attendances/direct-correction', [FlaggedAttendanceController::class, 'directCorrection']);
    });

    // --- Rekap Daftar Hadir (desain v2: semua absen, satu baris per karyawan per tanggal) ------------
    Route::middleware('can:rekap-hadir.lihat')->group(function () {
        Route::get('/attendance-records', [AttendanceRecordController::class, 'index']);
        Route::get('/attendance-records/summary', [AttendanceRecordController::class, 'summary']);
        Route::get('/attendance-records/export', [AttendanceRecordController::class, 'export']);
    });

    // --- Absen manual oleh atasan / admin (desain v2) ----------------------------------------------
    // /context & /group-preview didaftarkan SEBELUM /{manual_attendance}.
    Route::middleware('can:absen-manual.kelola')->group(function () {
        Route::get('/manual-attendances/context', [ManualAttendanceController::class, 'context']);
        Route::get('/manual-attendances/group-preview', [ManualAttendanceController::class, 'groupPreview']);
        Route::post('/manual-attendances', [ManualAttendanceController::class, 'store']);
        Route::get('/manual-attendances/{manual_attendance}', [ManualAttendanceController::class, 'show']);
        Route::get('/manual-attendances/{manual_attendance}/attachment', [ManualAttendanceController::class, 'attachment']);
        Route::post('/manual-attendances/{manual_attendance}/cancel', [ManualAttendanceController::class, 'cancel']);
    });

    // --- Mood & Curhat (isi curhat hanya Admin SDM) ------------------------------------------
    Route::middleware('can:mood.lihat')->group(function () {
        Route::get('/wellbeing/summary', [WellbeingController::class, 'summary']);
        Route::get('/wellbeing/notes', [WellbeingController::class, 'index']);
        Route::get('/wellbeing/notes/{note}', [WellbeingController::class, 'show']);
        // PUT dan PATCH sama (klien HTTP web tidak punya PATCH).
        Route::match(['put', 'patch'], '/wellbeing/notes/{note}', [WellbeingController::class, 'update']);
    });

    // --- Layanan mandiri: Jenis Izin & Cuti, Aturan Pengajuan, Rekap Izin & Cuti, Slip Upah di Aplikasi ----
    Route::middleware('can:layanan-mandiri.atur')->group(function () {
        Route::apiResource('leave-types', LeaveTypeController::class)->except('show');
        // Aturan Pengajuan.
        Route::get('/request-settings', [SelfServiceSettingController::class, 'show']);
        Route::put('/request-settings', [SelfServiceSettingController::class, 'update']);
        Route::get('/leave-recap', LeaveRecapController::class);
        Route::get('/payslips', [PayslipController::class, 'index']);
        Route::get('/payslips/summary', [PayslipController::class, 'summary']);
        Route::get('/payslips/{period}/{employee}', [PayslipController::class, 'show']);
        Route::get('/payslips/{period}/{employee}/pdf', [PayslipController::class, 'pdf'])->middleware('can:upah.kelola');
        Route::post('/payslips/{period}/publish', [PayslipController::class, 'publish']);
        Route::post('/payslips/{period}/notify', [PayslipController::class, 'notify']);
    });

    // --- Approval Izin/Cuti (izin, cuti, dinas luar yang sudah disetujui atasan) -------
    // /summary & /verify-bulk didaftarkan SEBELUM /{id}.
    Route::middleware('can:pengajuan.verifikasi')->group(function () {
        Route::get('/leave-requests', [SelfServiceRequestController::class, 'index']);
        Route::get('/leave-requests/summary', [SelfServiceRequestController::class, 'summary']);
        Route::get('/leave-requests/export', [SelfServiceRequestController::class, 'export']);
        Route::post('/leave-requests/verify-bulk', [SelfServiceRequestController::class, 'verifyBulk']);
        Route::post('/leave-requests/reject-bulk', [SelfServiceRequestController::class, 'rejectBulk']);
        Route::get('/leave-requests/{selfServiceRequest}', [SelfServiceRequestController::class, 'show']);
        Route::get('/leave-requests/{selfServiceRequest}/attachments/{file}', [SelfServiceRequestController::class, 'attachment']);
        Route::post('/leave-requests/{selfServiceRequest}/verify', [SelfServiceRequestController::class, 'verify']);
        Route::post('/leave-requests/{selfServiceRequest}/reject', [SelfServiceRequestController::class, 'reject']);
    });

    // --- Approval Lembur (desain v2: lembur dari aplikasi, dipisah dari Approval Izin/Cuti) -------------
    // /summary & /approve-bulk didaftarkan SEBELUM /{id}. Menyesuaikan jam butuh lembur.sesuaikan (diperiksa di controller).
    Route::middleware('can:lembur.approval')->group(function () {
        Route::get('/overtime-requests', [OvertimeRequestController::class, 'index']);
        Route::get('/overtime-requests/summary', [OvertimeRequestController::class, 'summary']);
        Route::get('/overtime-requests/export', [OvertimeRequestController::class, 'export']);
        Route::post('/overtime-requests/approve-bulk', [OvertimeRequestController::class, 'approveBulk']);
        Route::post('/overtime-requests/reject-bulk', [OvertimeRequestController::class, 'rejectBulk']);
        Route::get('/overtime-requests/{selfServiceRequest}', [OvertimeRequestController::class, 'show']);
        Route::post('/overtime-requests/{selfServiceRequest}/calculate', [OvertimeRequestController::class, 'calculate']);
        Route::post('/overtime-requests/{selfServiceRequest}/approve', [OvertimeRequestController::class, 'approve']);
        Route::post('/overtime-requests/{selfServiceRequest}/reject', [OvertimeRequestController::class, 'reject']);
    });

    // --- Rekap Lembur (desain v2: hanya lembur disetujui) -------------------------------------------
    // /summary & /export didaftarkan SEBELUM /{employee}.
    Route::middleware('can:lembur.rekap')->group(function () {
        Route::get('/overtime-recap', [OvertimeRecapController::class, 'index']);
        Route::get('/overtime-recap/summary', [OvertimeRecapController::class, 'summary']);
        Route::get('/overtime-recap/export', [OvertimeRecapController::class, 'export']);
        Route::get('/overtime-recap/{employee}', [OvertimeRecapController::class, 'show'])->middleware('sub-unit');
        Route::get('/overtime-recap/{employee}/export', [OvertimeRecapController::class, 'exportEmployee'])->middleware('sub-unit');
    });
});

/*
|--------------------------------------------------------------------------
| API APLIKASI MOBILE  /api/v1/mobile/*  (mobile/docs/API-MOBILE.md)
|--------------------------------------------------------------------------
| Respons { data, meta? }, error { message, code, data? } (lihat App\Support\Mobile\MobileResponse).
| Token aplikasi (ability "mobile") hanya berlaku di sini; middleware "mobile" memeriksa akun, perangkat terikat,
| dan menyimpan header X-Pending-Events. Akun tanpa peran web pun boleh login di sini.
*/
Route::prefix('mobile')->group(function () {
    Route::post('/login', [MobileAuthController::class, 'login']);
    Route::post('/refresh', [MobileAuthController::class, 'refresh']);

    Route::middleware(['auth:sanctum', 'mobile'])->group(function () {
        Route::post('/logout', [MobileAuthController::class, 'logout']);
        Route::get('/me', [MobileAuthController::class, 'me']);
        Route::post('/change-password', [MobileAuthController::class, 'changePassword']);
        Route::get('/server-time', [MobileAuthController::class, 'serverTime']);

        Route::get('/profile', MobileProfileController::class);

        // Absen sendiri, riwayat, jadwal (tahap 1)
        Route::get('/today', [MobileAttendanceController::class, 'today']);
        Route::get('/work-locations', [MobileAttendanceController::class, 'workLocations']);
        Route::post('/attendance-events', [MobileAttendanceController::class, 'store']);
        Route::get('/attendance-history', [MobileAttendanceController::class, 'history']);
        Route::get('/attendance-history/{date}', [MobileAttendanceController::class, 'historyDay']);
        Route::get('/schedules', [MobileAttendanceController::class, 'schedules']);

        // Absen oleh atasan (tahap 1)
        Route::get('/subordinates', [MobileAttendanceController::class, 'subordinates']);
        Route::post('/subordinate-attendance-events', [MobileAttendanceController::class, 'storeForSubordinates']);
        Route::get('/subordinate-attendance-events', [MobileAttendanceController::class, 'recordedForSubordinates']);

        // Notifikasi & token push FCM perangkat ini
        Route::get('/notifications', [MobileOrganizationController::class, 'notifications']);
        Route::post('/devices/push-token', [MobilePushTokenController::class, 'store']);
        Route::delete('/devices/push-token', [MobilePushTokenController::class, 'destroy']);
        Route::post('/notifications/read', [MobileOrganizationController::class, 'readNotifications']);

        // Layanan mandiri (tahap 2): izin & cuti, lembur, slip upah, kelompok kerja, riwayat jabatan
        Route::get('/leave-summary', [MobileLeaveController::class, 'summary']);
        Route::get('/leave-types', [MobileLeaveController::class, 'types']);
        Route::get('/leave-requests', [MobileLeaveController::class, 'index']);
        Route::post('/leave-requests', [MobileLeaveController::class, 'store']);
        Route::post('/leave-requests/{id}/cancel', [MobileLeaveController::class, 'cancel']);
        Route::get('/leave-substitutes', [MobileLeaveController::class, 'substitutes']);
        Route::get('/overtimes', [MobileOvertimeController::class, 'index']);
        Route::get('/overtimes/subordinate-proposals', [MobileOvertimeController::class, 'subordinateProposals']);
        Route::get('/overtimes/candidates', [MobileOvertimeController::class, 'candidates']);
        Route::get('/overtimes/batches/{batchId}', [MobileOvertimeController::class, 'batch']);
        Route::post('/overtimes', [MobileOvertimeController::class, 'store']);
        Route::get('/payslips', [MobilePayslipController::class, 'index']);
        Route::get('/payslips/{period}', [MobilePayslipController::class, 'show']);
        Route::get('/payslips/{period}/pdf', [MobilePayslipController::class, 'pdf']);
        Route::get('/work-group', [MobileOrganizationController::class, 'workGroup']);
        Route::get('/assignment-history', [MobileOrganizationController::class, 'assignmentHistory']);
        Route::get('/organization', [MobileOrganizationController::class, 'organization']);

        // Persetujuan atasan (tahap 2)
        Route::get('/approvals', [MobileApprovalController::class, 'index']);
        Route::post('/approvals/decide-bulk', [MobileApprovalController::class, 'decideBulk']);
        Route::get('/approvals/{id}', [MobileApprovalController::class, 'show']);
        Route::post('/approvals/{id}/decision', [MobileApprovalController::class, 'decide']);
        Route::get('/approvals/{id}/attachments/{file}', [MobileApprovalController::class, 'attachment']);

        // --- Panel Admin Sub Unit & Superadmin (akun berperan web di aplikasi, desain mobile 28 Nov 2026) ----------
        // Hak akses = ability peran (sama dengan web); sebagian besar memakai controller web yang sama (bentuk respons
        // web { success, message, data }). Lihat MobileAdminController.
        Route::prefix('admin')->group(function () {
            Route::get('/overview', [MobileAdminController::class, 'overview'])->middleware('can:rekap-hadir.lihat');
            Route::middleware('can:absen-manual.kelola')->group(function () {
                Route::get('/clock-candidates', [MobileAdminController::class, 'clockCandidates']);
                Route::post('/clock', [MobileAdminController::class, 'clock']);
            });
            Route::middleware('can:rekap-hadir.lihat')->group(function () {
                Route::get('/attendance-records', [AttendanceRecordController::class, 'index']);
                Route::get('/attendance-records/summary', [AttendanceRecordController::class, 'summary']);
                Route::get('/attendance-records/export', [AttendanceRecordController::class, 'export']);
            });
            Route::middleware(['can:rekap-hadir.lihat', 'sub-unit'])->group(function () {
                Route::get('/employees/{employee}/attendance-calendar', [EmployeeHistoryController::class, 'calendar']);
                Route::get('/employees/{employee}/attendance-records', [EmployeeHistoryController::class, 'records']);
                Route::get('/employees/{employee}/attendance-records/{date}', [EmployeeHistoryController::class, 'day']);
            });
            Route::middleware('can:pengajuan.verifikasi')->group(function () {
                Route::get('/leave-requests', [SelfServiceRequestController::class, 'index']);
                Route::get('/leave-requests/summary', [SelfServiceRequestController::class, 'summary']);
                Route::post('/leave-requests/verify-bulk', [SelfServiceRequestController::class, 'verifyBulk']);
                Route::post('/leave-requests/reject-bulk', [SelfServiceRequestController::class, 'rejectBulk']);
                Route::get('/leave-requests/{selfServiceRequest}', [SelfServiceRequestController::class, 'show']);
                Route::get('/leave-requests/{selfServiceRequest}/attachments/{file}', [SelfServiceRequestController::class, 'attachment']);
                Route::post('/leave-requests/{selfServiceRequest}/verify', [SelfServiceRequestController::class, 'verify']);
                Route::post('/leave-requests/{selfServiceRequest}/reject', [SelfServiceRequestController::class, 'reject']);
            });
            Route::middleware('can:lembur.approval')->group(function () {
                Route::get('/overtime-requests', [OvertimeRequestController::class, 'index']);
                Route::get('/overtime-requests/summary', [OvertimeRequestController::class, 'summary']);
                Route::post('/overtime-requests/approve-bulk', [OvertimeRequestController::class, 'approveBulk']);
                Route::post('/overtime-requests/reject-bulk', [OvertimeRequestController::class, 'rejectBulk']);
                Route::get('/overtime-requests/{selfServiceRequest}', [OvertimeRequestController::class, 'show']);
                Route::post('/overtime-requests/{selfServiceRequest}/calculate', [OvertimeRequestController::class, 'calculate']);
                Route::post('/overtime-requests/{selfServiceRequest}/approve', [OvertimeRequestController::class, 'approve']);
                Route::post('/overtime-requests/{selfServiceRequest}/reject', [OvertimeRequestController::class, 'reject']);
            });
            Route::middleware('can:lembur.rekap')->group(function () {
                Route::get('/overtime-recap', [OvertimeRecapController::class, 'index']);
                Route::get('/overtime-recap/summary', [OvertimeRecapController::class, 'summary']);
                Route::get('/overtime-recap/export', [OvertimeRecapController::class, 'export']);
            });
            Route::middleware('can:upah.kelola')->group(function () {
                Route::get('/payroll-recap', [MobileAdminController::class, 'payrollRecap']);
                Route::get('/payroll-recap/pdf', [MobileAdminController::class, 'payrollPdf']);
            });
        });
    });
});
