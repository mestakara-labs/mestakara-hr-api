<?php

namespace App\Providers;

use App\Enums\Ability;
use App\Models\Employee;
use App\Models\User;
use App\Observers\EmployeeAccountObserver;
use App\Services\Dashboard\AttendanceMonths;
use App\Services\Dashboard\DashboardCache;
use App\Services\Dashboard\PayrollMonths;
use App\Services\Dashboard\WorkforceFacts;
use App\Services\Mobile\SupervisorTree;
use App\Support\ApiDocumentation;
use App\Support\SubUnitAccess;
use Dedoc\Scramble\Scramble;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Dashboard: data karyawan & Daftar Upah per bulan dihitung SEKALI per permintaan, dipakai bersama semua widget.
        foreach ([WorkforceFacts::class, PayrollMonths::class, AttendanceMonths::class, SupervisorTree::class] as $service) {
            $this->onePerRequest($service);
        }

        // Cache hitungan bulanan dashboard: satu per proses (catatan perubahan tertunda dibawa ke pembacaan berikutnya).
        $this->app->singleton(DashboardCache::class);

        // Cakupan sub unit akun yang sedang login (Admin SDM / tanpa login = tidak dibatasi).
        $this->app->bind(SubUnitAccess::class, fn (Application $app) => SubUnitAccess::of($app['auth']->user()));
    }

    /**
     * Satu instance per permintaan HTTP, disimpan di objek request. Bukan scoped binding, karena instance scoped
     * tetap hidup untuk permintaan berikutnya di proses yang sama (pengujian, server yang tidak di-restart per request)
     * sehingga hasil hitungan lama ikut terpakai.
     */
    private function onePerRequest(string $service): void
    {
        $this->app->bind($service, function (Application $app) use ($service) {
            $remembered = $app->make('request')->attributes;
            if (! $remembered->has($service)) {
                $remembered->set($service, $app->build($service));
            }

            return $remembered->get($service);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Dokumentasi API (/docs/api): respons error memakai bentuk standar aplikasi.
        Scramble::configure()->withDocumentTransformers(
            fn ($openApi) => ApiDocumentation::useStandardErrorResponses($openApi),
        );

        Gate::before(fn (User $user, string $ability) => self::checkAbility($user, $ability));

        /*
         * Rentang tanggal untuk kolom DATE: ->whereDateBetween('date', '2026-11-01', '2026-11-30'). Dibandingkan per
         * tanggal (whereDate) supaya tepat juga di SQLite, yang menyimpan kolom ber-cast date dengan jam 00:00:00.
         */
        QueryBuilder::macro('whereDateBetween', function (string $column, string $from, string $to) {
            /** @var QueryBuilder $this */
            return $this->whereDate($column, '>=', $from)->whereDate($column, '<=', $to);
        });

        // Nama, email, NIK, No. Registrasi karyawan disalin ke akun loginnya.
        Employee::observe(EmployeeAccountObserver::class);

        // Perubahan data menghapus cache hitungan bulanan dashboard yang terdampak (lihat DashboardCache).
        Event::listen(['eloquent.saved: *', 'eloquent.deleted: *'], function (string $event, array $payload) {
            if (($payload[0] ?? null) instanceof Model) {
                $this->app->make(DashboardCache::class)->modelChanged($payload[0]);
            }
        });
        $this->app->terminating(fn () => $this->app->make(DashboardCache::class)->endRequest());
        Queue::after(fn () => $this->app->make(DashboardCache::class)->endRequest());
    }

    /**
     * Pemeriksa semua ability di App\Enums\Ability (middleware "can:<ability>", Gate::allows, dst.) memakai matriks
     * UserRole::abilities(). Ditolak = 403 "Anda tidak memiliki akses ke data ini.". null = bukan ability matriks.
     */
    private static function checkAbility(User $user, string $ability): ?Response
    {
        $known = Ability::tryFrom($ability);
        if ($known === null) {
            return null;
        }

        return $user->hasAbility($known) ? Response::allow() : Response::deny('Anda tidak memiliki akses ke data ini.');
    }
}
