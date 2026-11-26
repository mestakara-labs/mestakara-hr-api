<?php

namespace App\Services\Dashboard;

use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\AttendanceImportBatch;
use App\Models\AttendanceImportConflict;
use App\Models\AuditLog;
use App\Models\File;
use App\Models\ManualAttendance;
use App\Models\MobileNotification;
use App\Models\MobileRefreshToken;
use App\Models\OvertimeEntry;
use App\Models\PayrollDeduction;
use App\Models\PayrollDeductionChange;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodEvent;
use App\Models\PayrollSnapshotRow;
use App\Models\PayrollSnapshotSigner;
use App\Models\PayslipReceipt;
use App\Models\Schedule;
use App\Models\ScheduleChange;
use App\Models\SchedulePeriod;
use App\Models\SelfServiceRequest;
use App\Models\SignatureSection;
use App\Models\SignatureSectionSigner;
use App\Models\SignatureSetting;
use App\Models\SupervisorChange;
use App\Models\User;
use App\Models\UserAccountEvent;
use App\Models\UserDevice;
use App\Models\WellbeingNote;
use App\Models\WellbeingNoteAccessLog;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * CACHE HITUNGAN PER BULAN untuk dashboard & analitik: baris Daftar Upah dan ringkasan absensi/lembur satu bulan.
 * Disimpan di cache Laravel (CACHE_STORE), satu entri per jenis × bulan × cakupan sub unit (ditimpa, tidak menumpuk).
 *
 * Kapan dihitung ulang: setiap entri menyimpan "versi" saat dihitung. Versi berubah bila data sumbernya berubah:
 *   - absensi harian, lembur, potongan, status kunci periode  -> versi BULAN itu saja
 *   - data lain (karyawan, penugasan, skema upah, rekening, cost center, Pengaturan Lembur, master, ...) -> versi SEMUA bulan
 *   - bulan yang Daftar Upah-nya dikunci hanya memakai versi bulannya (potret tidak berubah sampai dibuka kuncinya)
 * Perubahan dicatat dari event model (lihat modelChanged) dan dari tulisan massal yang tidak memicu event
 * (AttendanceDayService, PayrollLockService memanggil touchMonth). Penulisan versi ke cache ditunda sampai akhir
 * permintaan / sebelum pembacaan berikutnya, supaya impor ribuan baris cukup menulis beberapa kunci.
 *
 * Satu instance per proses (singleton), karena catatan yang tertunda harus sampai ke pembacaan berikutnya.
 */
class DashboardCache
{
    /** Model yang tidak memengaruhi angka Daftar Upah & absensi bulanan: perubahannya tidak menghapus cache. */
    private const IGNORED_MODELS = [
        AttendanceEvent::class, AttendanceEventReview::class, AttendanceImportBatch::class, AttendanceImportConflict::class,
        AuditLog::class, File::class, ManualAttendance::class, MobileNotification::class, MobileRefreshToken::class,
        PayrollDeductionChange::class, PayrollPeriodEvent::class, PayrollSnapshotRow::class, PayrollSnapshotSigner::class,
        PayslipReceipt::class, Schedule::class, ScheduleChange::class, SchedulePeriod::class, SelfServiceRequest::class,
        SignatureSection::class, SignatureSectionSigner::class, SignatureSetting::class, SupervisorChange::class,
        User::class, UserAccountEvent::class, UserDevice::class, WellbeingNote::class, WellbeingNoteAccessLog::class,
    ];

    private const PREFIX = 'dashboard-month';

    private bool $pendingAll = false;

    /** @var array<string, true> bulan YYYY-MM yang berubah, belum ditulis ke cache */
    private array $pendingMonths = [];

    /** @var array<string, string> versi yang sudah dibaca dalam permintaan ini (dikosongkan di endRequest) */
    private array $versions = [];

    public function __construct(private Repository $cache) {}

    /**
     * Hasil $compute untuk jenis & bulan itu; dihitung ulang hanya bila versinya berubah.
     *
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    public function remember(string $kind, string $month, string $scope, bool $locked, Closure $compute): mixed
    {
        $this->flush();
        $version = $this->version($month, $locked);
        $key = self::PREFIX.":{$kind}:{$scope}:{$month}";
        $entry = $this->cache->get($key);

        if (is_array($entry) && ($entry['version'] ?? null) === $version) {
            return $entry['data'];
        }

        $data = $compute();
        $this->cache->forever($key, ['version' => $version, 'data' => $data]);

        return $data;
    }

    /** Data satu bulan berubah (YYYY-MM). */
    public function touchMonth(string $month): void
    {
        $this->pendingMonths[$month] = true;
    }

    /** Data yang dipakai semua bulan berubah. */
    public function touchAll(): void
    {
        $this->pendingAll = true;
    }

    /** Pemetaan event model (saved/deleted) ke bulan yang terdampak. */
    public function modelChanged(Model $model): void
    {
        if (in_array($model::class, self::IGNORED_MODELS, true)) {
            return;
        }

        $months = match (true) {
            $model instanceof AttendanceDay, $model instanceof OvertimeEntry => [$model->date, $model->getOriginal('date')],
            $model instanceof PayrollDeduction, $model instanceof PayrollPeriod => [$model->period, $model->getOriginal('period')],
            default => null,
        };

        if ($months === null) {
            $this->touchAll();

            return;
        }

        foreach ($months as $value) {
            if ($value !== null) {
                $this->touchMonth(substr($value instanceof DateTimeInterface ? $value->format('Y-m-d') : (string) $value, 0, 7));
            }
        }
    }

    /** Tulis catatan perubahan yang tertunda ke cache. */
    public function flush(): void
    {
        if (! $this->pendingAll && $this->pendingMonths === []) {
            return;
        }

        $keys = array_map(fn (string $month) => self::PREFIX.":version:{$month}", array_keys($this->pendingMonths));
        if ($this->pendingAll) {
            $keys[] = self::PREFIX.':version:all';
        }
        $this->pendingAll = false;
        $this->pendingMonths = [];

        $token = (string) Str::uuid7();
        foreach ($keys as $key) {
            $this->cache->forever($key, $token);
            unset($this->versions[$key]);
        }
    }

    /** Akhir permintaan / job: tulis perubahan tertunda dan lupakan versi yang dibaca (proses bisa melayani permintaan lain). */
    public function endRequest(): void
    {
        $this->flush();
        $this->versions = [];
    }

    private function version(string $month, bool $locked): string
    {
        $monthVersion = $this->currentVersion(self::PREFIX.":version:{$month}");

        return $locked ? "locked:{$monthVersion}" : $this->currentVersion(self::PREFIX.':version:all').":{$monthVersion}";
    }

    /** Versi yang tersimpan; kunci yang belum ada (cache baru / dibersihkan) diberi versi baru supaya entri lama tidak cocok. */
    private function currentVersion(string $key): string
    {
        if (isset($this->versions[$key])) {
            return $this->versions[$key];
        }

        $version = $this->cache->get($key);
        if (! is_string($version)) {
            $version = (string) Str::uuid7();
            $this->cache->forever($key, $version);
        }

        return $this->versions[$key] = $version;
    }
}
