<?php

namespace App\Enums;

use App\Models;
use Illuminate\Database\Eloquent\Model;

/**
 * Jenis data di log audit (audit_logs.entity_type). Nilai = kode stabil untuk filter front end; label() = teks tampilan.
 */
enum AuditEntity: string
{
    // Kepegawaian
    case Employee = 'karyawan';
    case EmployeeEducation = 'pendidikan-karyawan';
    case EmployeeFamilyMember = 'keluarga-karyawan';
    case EmployeeBankAccount = 'rekening-bank';
    case EmployeeCostCenter = 'cost-center-karyawan';
    case EmployeeWageScheme = 'skema-upah';
    case PositionAssignment = 'jabatan-karyawan';
    case SupervisorChange = 'atasan';
    case Transfer = 'mutasi';
    case TransferItem = 'mutasi-karyawan';
    case Activation = 'penambahan';
    case ActivationItem = 'penambahan-karyawan';
    case Termination = 'penonaktifan';
    case TerminationItem = 'penonaktifan-karyawan';

    // Jadwal & regu
    case WorkGroup = 'regu';
    case WorkGroupMember = 'anggota-regu';
    case SchedulePeriod = 'jadwal';
    case ScheduleCell = 'sel-jadwal';

    // Master
    case OrganizationDecree = 'sk-organisasi';
    case Division = 'bidang';
    case Position = 'jabatan';
    case SubUnit = 'sub-unit';
    case PlacementCategory = 'kategori-objek';
    case PlacementObject = 'objek-penempatan';
    case Shift = 'shift';
    case Holiday = 'hari-libur';
    case WorkPattern = 'pola-kerja';
    case PatternSlot = 'slot-pola';
    case CostCenter = 'cost-center';
    case PayrollGroup = 'kelompok-upah';
    case OvertimeSetting = 'pengaturan-lembur';
    case SignatureSetting = 'penanda-tangan';

    // Upah, absensi, akun
    case PayrollDeduction = 'potongan-upah';
    case PayrollPeriod = 'periode-upah';
    case AttendanceUpload = 'unggah-absensi';
    case DwRecommendation = 'lembur-dw';
    case User = 'akun';

    // Aplikasi mobile & layanan mandiri
    /** Akun karyawan tanpa peran web (hanya aplikasi mobile): buat, ubah, reset sandi, lepas HP, cabut token, aktif/nonaktif. */
    case MobileAccount = 'akun-mobile';
    case AttendanceLocation = 'lokasi-absen';
    case LeaveType = 'jenis-izin-cuti';
    case SelfServiceSetting = 'aturan-pengajuan';
    case SelfServiceRequest = 'pengajuan';
    /** Approval Lembur (pengajuan lembur dari aplikasi): disetujui, disesuaikan, ditolak. */
    case OvertimeRequest = 'lembur';
    /** Absen manual oleh atasan / admin: dibuat, dibatalkan. */
    case ManualAttendance = 'absen-manual';
    /** Konversi Finger Print: diterapkan, dibatalkan. */
    case FingerprintConversion = 'konversi-finger-print';
    case MachineIdMapping = 'pemetaan-id-mesin';
    case FingerprintConversionSetting = 'pengaturan-finger-print';

    public function label(): string
    {
        return match ($this) {
            self::Employee => 'Karyawan',
            self::EmployeeEducation => 'Pendidikan Karyawan',
            self::EmployeeFamilyMember => 'Keluarga Karyawan',
            self::EmployeeBankAccount => 'Rekening Bank',
            self::EmployeeCostCenter => 'Cost Center Karyawan',
            self::EmployeeWageScheme => 'Skema Upah',
            self::PositionAssignment => 'Jabatan Karyawan',
            self::SupervisorChange => 'Atasan Langsung',
            self::Transfer => 'Mutasi & Penempatan',
            self::TransferItem => 'Karyawan Mutasi',
            self::Activation => 'Penambahan Karyawan',
            self::ActivationItem => 'Karyawan Penambahan',
            self::Termination => 'Penonaktifan Karyawan',
            self::TerminationItem => 'Karyawan Penonaktifan',
            self::WorkGroup => 'Regu Kerja',
            self::WorkGroupMember => 'Anggota Regu',
            self::SchedulePeriod => 'Jadwal Kerja',
            self::ScheduleCell => 'Sel Jadwal',
            self::OrganizationDecree => 'SK Organisasi',
            self::Division => 'Bidang',
            self::Position => 'Jabatan',
            self::SubUnit => 'Sub Unit',
            self::PlacementCategory => 'Kategori Objek',
            self::PlacementObject => 'Objek Penempatan',
            self::Shift => 'Shift',
            self::Holiday => 'Hari Libur',
            self::WorkPattern => 'Pola Kerja',
            self::PatternSlot => 'Slot Pola',
            self::CostCenter => 'Cost Center',
            self::PayrollGroup => 'Kelompok Daftar Upah',
            self::OvertimeSetting => 'Pengaturan Lembur',
            self::SignatureSetting => 'Penanda Tangan',
            self::PayrollDeduction => 'Potongan Daftar Upah',
            self::PayrollPeriod => 'Periode Upah',
            self::AttendanceUpload => 'Unggah Absensi',
            self::DwRecommendation => 'Rekomendasi Lembur DW',
            self::User => 'Akun',
            self::MobileAccount => 'Akun Mobile',
            self::AttendanceLocation => 'Lokasi Absen',
            self::LeaveType => 'Jenis Izin & Cuti',
            self::SelfServiceSetting => 'Aturan Pengajuan',
            self::SelfServiceRequest => 'Pengajuan',
            self::OvertimeRequest => 'Lembur',
            self::ManualAttendance => 'Absen Manual',
            self::FingerprintConversion => 'Konversi Finger Print',
            self::MachineIdMapping => 'Pemetaan ID Mesin',
            self::FingerprintConversionSetting => 'Pengaturan Finger Print',
        };
    }

    /** Jenis data untuk model yang memakai trait Auditable. */
    public static function ofModel(Model $model): self
    {
        return match ($model::class) {
            Models\Employee::class => self::Employee,
            Models\EmployeeEducation::class => self::EmployeeEducation,
            Models\EmployeeFamilyMember::class => self::EmployeeFamilyMember,
            Models\EmployeeBankAccount::class => self::EmployeeBankAccount,
            Models\EmployeeCostCenter::class => self::EmployeeCostCenter,
            Models\EmployeeWageScheme::class => self::EmployeeWageScheme,
            Models\PositionAssignment::class => self::PositionAssignment,
            Models\Transfer::class => self::Transfer,
            Models\TransferItem::class => self::TransferItem,
            Models\EmployeeActivation::class => self::Activation,
            Models\EmployeeActivationItem::class => self::ActivationItem,
            Models\EmployeeTermination::class => self::Termination,
            Models\EmployeeTerminationItem::class => self::TerminationItem,
            Models\WorkGroup::class => self::WorkGroup,
            Models\WorkGroupMember::class => self::WorkGroupMember,
            Models\SchedulePeriod::class => self::SchedulePeriod,
            Models\ScheduleChange::class => self::ScheduleCell,
            Models\OrganizationDecree::class => self::OrganizationDecree,
            Models\Division::class => self::Division,
            Models\Position::class => self::Position,
            Models\SubUnit::class => self::SubUnit,
            Models\PlacementCategory::class => self::PlacementCategory,
            Models\PlacementObject::class => self::PlacementObject,
            Models\Shift::class => self::Shift,
            Models\Holiday::class => self::Holiday,
            Models\WorkPattern::class => self::WorkPattern,
            Models\PatternSlot::class => self::PatternSlot,
            Models\CostCenter::class => self::CostCenter,
            Models\PayrollGroup::class => self::PayrollGroup,
            Models\OvertimeSetting::class => self::OvertimeSetting,
            Models\SignatureSetting::class, Models\SignatureSection::class, Models\SignatureSectionSigner::class => self::SignatureSetting,
            Models\PayrollDeduction::class => self::PayrollDeduction,
            Models\User::class => $model->getAttribute('role') === null ? self::MobileAccount : self::User,
            Models\AttendanceLocation::class => self::AttendanceLocation,
            Models\LeaveType::class => self::LeaveType,
            Models\SelfServiceSetting::class => self::SelfServiceSetting,
            Models\MachineIdMapping::class => self::MachineIdMapping,
            Models\FingerprintConversionSetting::class => self::FingerprintConversionSetting,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $entity) => $entity->value, self::cases());
    }
}
