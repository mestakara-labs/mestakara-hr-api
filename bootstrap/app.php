<?php

use App\Http\Middleware\EnsureMobileSession;
use App\Http\Middleware\EnsureSubUnitAccess;
use App\Http\Middleware\EnsureWebAccess;
use App\Support\ApiResponse;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Semua endpoint API diawali /api/v1 (sesuai BACKEND_URL di front end).
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // "sub-unit": Admin Sub Unit hanya boleh membuka data sub unitnya (lihat App\Http\Middleware\EnsureSubUnitAccess).
        // "web-account": hanya akun berperan & token web (akun tanpa peran = hanya aplikasi mobile, ditolak 403).
        // "mobile": token aplikasi mobile, akun aktif, perangkat masih terikat (lihat EnsureMobileSession).
        $middleware->alias([
            'sub-unit' => EnsureSubUnitAccess::class,
            'web-account' => EnsureWebAccess::class,
            'mobile' => EnsureMobileSession::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($isApi);

        /*
         * API MOBILE (/api/v1/mobile/*) memakai bentuk error sendiri, sesuai mobile/docs/API-MOBILE.md:
         * { message, code, data?, errors? }. Didaftarkan paling awal supaya menang dari bentuk web di bawah.
         */
        $isMobile = fn (Request $request) => $request->is('api/v1/mobile/*');
        $exceptions->render(function (Throwable $e, Request $request) use ($isMobile) {
            if (! $isMobile($request)) {
                return null;
            }

            return match (true) {
                $e instanceof MobileException => MobileResponse::error($e->getStatusCode(), $e->getMessage(), $e->errorCode, $e->data),
                $e instanceof ValidationException => MobileResponse::error(422, collect($e->errors())->flatten()->first() ?? 'Data yang dikirim belum benar.', 'validation_failed', null, $e->errors()),
                $e instanceof AuthenticationException => MobileResponse::error(401, 'Sesi tidak berlaku. Silakan login kembali.', 'unauthenticated'),
                $e instanceof NotFoundHttpException => MobileResponse::error(404, $e->getPrevious() instanceof ModelNotFoundException || $e->getMessage() === '' ? 'Data tidak ditemukan.' : $e->getMessage(), 'not_found'),
                $e instanceof HttpException => MobileResponse::error($e->getStatusCode(), $e->getMessage() ?: 'Permintaan tidak dapat diproses.', $e->getStatusCode() === 403 ? 'forbidden' : 'error'),
                default => null,
            };
        });

        /*
         * Semua error API diubah ke bentuk standar { success, message, data, errors? }
         * (lihat App\Support\ApiResponse), supaya front end cukup membaca satu bentuk.
         */

        // 422 — isian tidak valid / aturan bisnis dilanggar. errors = { isian: [pesan] }; message = pesan pertama
        // (sama dengan mobile), supaya alasannya tetap terbaca walau front end hanya menampilkan message.
        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiResponse::error(collect($e->errors())->flatten()->first() ?? 'Data yang dikirim belum benar.', 422, $e->errors());
            }
        });

        // 401 — belum login atau token sudah tidak berlaku.
        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiResponse::error('Sesi login tidak valid. Silakan login kembali.', 401);
            }
        });

        // 404 — alamat tidak ada, data (id) tidak ditemukan, atau abort(404, 'pesan') dari kode.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                $message = match (true) {
                    $request->route() === null => 'Alamat API tidak ditemukan.',
                    $e->getPrevious() instanceof ModelNotFoundException => 'Data tidak ditemukan.',
                    default => $e->getMessage() ?: 'Data tidak ditemukan.',
                };

                return ApiResponse::error($message, 404);
            }
        });

        // Error HTTP lain yang sengaja dilempar dengan abort(409, 'pesan'), dst.
        $exceptions->render(function (HttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiResponse::error($e->getMessage() ?: 'Permintaan tidak dapat diproses.', $e->getStatusCode());
            }
        });
    })->create();
