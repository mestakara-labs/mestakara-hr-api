<?php

namespace App\Enums;

/**
 * Kemampuan (ability) akun login. Satu nilai = satu kelompok fitur.
 *
 * Matriks peran → ability ditulis di UserRole::abilities(). Route memeriksanya dengan middleware "can:<nilai>",
 * mis. ->middleware('can:master.kelola'). Front end menerima daftarnya di data user login (/login, /me).
 */
enum Ability: string
{
    case DashboardView = 'dashboard.lihat';
    case AnalyticsView = 'analitik.lihat';
    case EmployeeView = 'karyawan.lihat';
    /** Data diri karyawan: alamat, telepon, email, pendidikan, keluarga, foto, dst. */
    case EmployeeEditPersonal = 'karyawan.ubah-data-diri';
    /** Data penting karyawan: NIK, No. Registrasi, status kepegawaian, tanggal masuk, rekening bank. */
    case EmployeeEditImportant = 'karyawan.ubah-data-penting';
    case AttendanceManage = 'absensi.kelola';
    case OvertimeManage = 'lembur.kelola';
    case ScheduleManage = 'jadwal.kelola';
    case WorkGroupManage = 'regu.kelola';
    /** Kunci & buka kembali periode Daftar Upah. */
    case PeriodLock = 'periode.kunci';
    case AssignmentManage = 'jabatan-karyawan.kelola';
    case TransferManage = 'mutasi.kelola';
    case ActivationManage = 'penambahan.kelola';
    case TerminationManage = 'penonaktifan.kelola';
    /** Skema upah, Daftar Upah, kelompok upah, cost center. */
    case PayrollManage = 'upah.kelola';
    /** Membaca data master (untuk pilihan di form). */
    case MasterView = 'master.lihat';
    /** Bidang, jabatan, sub unit, kategori & objek penempatan, pola, shift, hari libur, penanda tangan, pengaturan lembur. */
    case MasterManage = 'master.kelola';
    case AccountManage = 'akun.kelola';
    case AuditView = 'audit.lihat';

    // --- Aplikasi mobile & layanan mandiri ---
    /** Master Lokasi Absen (koordinat & radius). */
    case AttendanceLocationManage = 'lokasi-absen.kelola';
    /** Daftar & detail Akun & Perangkat (Admin Sub Unit: karyawan sub unitnya). */
    case MobileAccountView = 'akun-mobile.lihat';
    /** Reset kata sandi, lepas ikatan HP, cabut token (Admin Sub Unit: karyawan sub unitnya). */
    case MobileAccountAssist = 'akun-mobile.bantu';
    /** Buat akun (satu / massal), ubah username, aktif/nonaktif akun tanpa peran web. */
    case MobileAccountManage = 'akun-mobile.kelola';
    /** Daftar Absen Bertanda (Admin Sub Unit: sub unit pada tanggal absen). */
    case FlaggedAttendanceReview = 'absen-bertanda.tinjau';
    /** Mood & Curhat (isi curhat hanya Admin SDM). */
    case WellbeingView = 'mood.lihat';
    /** Verifikasi pengajuan izin, cuti, lembur, dinas luar yang sudah disetujui atasan. */
    case SelfServiceVerify = 'pengajuan.verifikasi';
    /** Jenis Izin & Cuti, Aturan Pengajuan, Rekap Izin & Cuti, Slip Upah di Aplikasi. */
    case SelfServiceConfigure = 'layanan-mandiri.atur';

    // --- Web admin desain v2 ---
    /** Approval Lembur: lihat, setujui, tolak, setujui massal (khusus Superadmin). */
    case OvertimeApproval = 'lembur.approval';
    /** Ubah jam lembur yang disetujui (khusus Superadmin). */
    case OvertimeAdjust = 'lembur.sesuaikan';
    /** Rekap Lembur + ekspor (Admin Sub Unit: sub unitnya). */
    case OvertimeRecap = 'lembur.rekap';
    /** Tambah Absen Karyawan oleh admin (per karyawan / per regu) dan batalkan (Admin Sub Unit: karyawan sub unitnya). */
    case ManualAttendanceManage = 'absen-manual.kelola';
    /** Rekap Daftar Hadir & detail absensi karyawan (Admin Sub Unit: sub unit pada tanggal absen). */
    case AttendanceRecapView = 'rekap-hadir.lihat';
}
