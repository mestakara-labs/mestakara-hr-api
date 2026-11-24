<?php

namespace App\Services\Attendance;

use Illuminate\Support\Carbon;

/**
 * KOLOM EXCEL REKAP DAFTAR HADIR: satu baris hasil AttendanceRecords::hydrate() menjadi 23 kolom. Dipakai ekspor
 * Rekap Daftar Hadir (semua karyawan) dan ekspor Daftar Kehadiran satu karyawan (detail absensi karyawan).
 */
class AttendanceRecordSheet
{
    public const HEADERS = [
        'Karyawan', 'NIK', 'No. Registrasi', 'Status Karyawan', 'Jabatan', 'Bidang', 'Subunit', 'Objek Penempatan', 'Regu',
        'Tanggal', 'Mode', 'Shift', 'Jam Masuk', 'Lokasi Masuk', 'Jarak Masuk (m)', 'Akurasi Masuk (m)', 'Ket. Masuk',
        'Jam Pulang', 'Lokasi Pulang', 'Jarak Pulang (m)', 'Ket. Pulang', 'Tanda', 'Dicatat Oleh',
    ];

    private const FLAG_LABELS = [
        'outside_area' => 'Di luar area', 'offline' => 'Offline', 'by_supervisor' => 'Oleh atasan', 'field_duty' => 'Dinas luar',
        'manual' => 'Manual', 'rejected_period_locked' => 'Ditolak: periode dikunci',
    ];

    /**
     * @param  array<string, mixed>  $item  baris AttendanceRecords::hydrate() (dengan employee)
     * @return list<string|int|null>
     */
    public static function row(array $item): array
    {
        $employee = $item['employee'];
        $in = $item['clock_in'];
        $out = $item['clock_out'];
        $shift = $item['shift'];
        $recorder = $item['recorded_by'];

        return [
            $employee['name'], $employee['nik'], $employee['registration_number'], $employee['employment_status'],
            $employee['position_title'], $employee['division_name'], $employee['sub_unit']['name'] ?? null,
            $employee['placement_object_name'], $employee['work_group_name'],
            Carbon::parse($item['date'])->format('d-m-Y'),
            $item['mode'] === 'field_duty' ? 'Dinas Luar' : 'Reguler',
            $shift === null ? null : "{$shift['name']} ({$shift['start']}-{$shift['end']})",
            $in['time'] ?? null, $in['location_name'] ?? null, $in['distance_m'] ?? null, $in['accuracy_m'] ?? null, self::noteText($in),
            $out['time'] ?? null, $out['location_name'] ?? null, $out['distance_m'] ?? null, self::noteText($out),
            implode(', ', array_map(fn (string $flag) => self::FLAG_LABELS[$flag] ?? $flag, $item['flags'])) ?: null,
            $recorder === null ? null : match ($recorder['type']) {
                'self' => 'Mandiri',
                'supervisor' => 'Atasan: '.$recorder['name'],
                default => 'Admin: '.$recorder['name'],
            },
        ];
    }

    /** @param  array<string, mixed>|null  $clock */
    private static function noteText(?array $clock): ?string
    {
        $note = $clock['note'] ?? null;
        if ($note === null) {
            return null;
        }

        return $note['minutes'] > 0 ? "{$note['label']} {$note['minutes']} menit" : $note['label'];
    }
}
