<?php

namespace Tests\Feature\Auth;

use App\Enums\Ability;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pengujian hak akses per route (middleware "can:<ability>", matriks UserRole::abilities()).
 * Penyaringan data per sub unit diuji terpisah (bagian B2).
 */
class RouteAbilityTest extends TestCase
{
    use RefreshDatabase;

    /** Route yang boleh dipakai semua akun login tanpa ability khusus. */
    private const OPEN_ROUTES = ['api/v1/login', 'api/v1/logout', 'api/v1/me'];

    /** Route aplikasi mobile tanpa token. */
    private const MOBILE_OPEN_ROUTES = ['api/v1/mobile/login', 'api/v1/mobile/refresh'];

    public function test_every_api_route_requires_a_known_ability(): void
    {
        $abilities = array_map(fn (Ability $ability) => "can:{$ability->value}", Ability::cases());
        $unguarded = collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/') && ! in_array($route->uri(), self::OPEN_ROUTES, true))
            // API aplikasi mobile dijaga middleware "mobile" (token aplikasi), bukan ability web.
            ->reject(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/mobile/')
                && (in_array('mobile', $route->gatherMiddleware(), true) || in_array($route->uri(), self::MOBILE_OPEN_ROUTES, true)))
            ->reject(fn (Route $route) => array_intersect($route->gatherMiddleware(), $abilities) !== [])
            ->map(fn (Route $route) => implode('|', $route->methods()).' '.$route->uri())
            ->values()
            ->all();

        $this->assertSame([], $unguarded, 'Route tanpa middleware "can:<ability>"');
    }

    /** Satu endpoint wakil untuk setiap ability yang TIDAK dimiliki Admin Sub Unit. */
    public static function adminSdmOnlyEndpoints(): array
    {
        return [
            'master.kelola' => ['postJson', '/api/v1/divisions'],
            'karyawan.ubah-data-penting' => ['postJson', '/api/v1/employees'],
            'periode.kunci' => ['postJson', '/api/v1/payroll/lock'],
            'jabatan-karyawan.kelola' => ['postJson', '/api/v1/position-assignments/supervisors'],
            'mutasi.kelola' => ['getJson', '/api/v1/transfers'],
            'penambahan.kelola' => ['getJson', '/api/v1/employee-activations'],
            'penonaktifan.kelola' => ['getJson', '/api/v1/employee-terminations'],
            'upah.kelola' => ['getJson', '/api/v1/cost-centers'],
            'akun.kelola' => ['getJson', '/api/v1/users'],
        ];
    }

    #[DataProvider('adminSdmOnlyEndpoints')]
    public function test_sub_unit_admin_is_refused_with_403(string $method, string $uri): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin()->create());

        $this->{$method}($uri)
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Anda tidak memiliki akses ke data ini.');
    }

    #[DataProvider('adminSdmOnlyEndpoints')]
    public function test_admin_sdm_passes_the_ability_check(string $method, string $uri): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->assertNotSame(403, $this->{$method}($uri)->status());
    }

    public function test_sub_unit_admin_may_use_its_own_abilities(): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin()->create());

        $this->getJson('/api/v1/employees')->assertOk();            // karyawan.lihat
        $this->getJson('/api/v1/divisions')->assertOk();            // master.lihat
        $this->getJson('/api/v1/shifts')->assertOk();               // master.lihat
        $this->getJson('/api/v1/work-groups')->assertOk();          // regu.kelola
        $this->assertNotSame(403, $this->getJson('/api/v1/attendance-imports')->status());  // absensi.kelola
        $this->assertNotSame(403, $this->getJson('/api/v1/dashboard')->status());           // dashboard.lihat
        $this->assertNotSame(403, $this->getJson('/api/v1/overtime-entries')->status());    // lembur.kelola
        $this->assertNotSame(403, $this->getJson('/api/v1/schedule-periods')->status());    // jadwal.kelola
    }

    /**
     * Desain v2 Bagian M: alamat baru (nama fitur) memakai action & middleware yang sama dengan alamat lama.
     */
    public function test_feature_named_paths_mirror_the_old_paths(): void
    {
        $aliases = [
            'employee-activations' => 'employee-additions',
            'employee-terminations' => 'employee-deactivations',
            'transfers' => 'employee-transfers',
            'position-assignments' => 'employee-positions',
            'users' => 'admin-accounts',
            'self-service-settings' => 'request-settings',
            'self-service-requests' => 'leave-requests',
        ];
        $signatures = fn (string $path) => collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => $route->uri() === "api/v1/{$path}" || str_starts_with($route->uri(), "api/v1/{$path}/"))
            ->map(fn (Route $route) => implode('|', $route->methods()).' '.substr($route->uri(), strlen("api/v1/{$path}"))
                .' '.$route->getActionName().' '.implode(',', $route->gatherMiddleware()))
            ->sort()
            ->values()
            ->all();

        foreach ($aliases as $old => $new) {
            $this->assertNotSame([], $signatures($old), $old);
            $this->assertSame($signatures($old), $signatures($new), "{$new} harus sama dengan {$old}");
        }

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/admin-accounts')->assertOk();
        $this->getJson('/api/v1/employee-additions')->assertOk();
        $this->getJson('/api/v1/leave-requests')->assertOk();
    }
}
