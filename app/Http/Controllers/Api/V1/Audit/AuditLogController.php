<?php

namespace App\Http\Controllers\Api\V1\Audit;

use App\Http\Controllers\Controller;
use App\Http\Requests\Audit\AuditLogIndexRequest;
use App\Http\Resources\Audit\AuditLogResource;
use App\Models\AuditLog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Log audit (hanya ability audit.lihat = Admin SDM).
 *
 *   GET /audit-logs?user_id=&entity_type=&action=&from=&to=&search=&page=&per_page=
 *
 * Berhalaman: data = { items: [...], meta: { current_page, per_page, total, last_page } }. Terbaru di atas.
 */
class AuditLogController extends Controller
{
    /**
     * Daftar log audit
     */
    public function index(AuditLogIndexRequest $request): JsonResponse
    {
        $search = trim((string) $request->validated('search'));

        $page = AuditLog::query()
            ->with('subUnit:id,name')
            ->when($request->validated('user_id'), fn ($query, $userId) => $query->where('user_id', $userId))
            ->when($request->validated('entity_type'), fn ($query, $type) => $query->where('entity_type', $type))
            ->when($request->validated('action'), fn ($query, $action) => $query->where('action', $action))
            ->when($request->validated('from'), fn ($query, $from) => $query->where('created_at', '>=', $from.' 00:00:00'))
            ->when($request->validated('to'), fn ($query, $to) => $query->where('created_at', '<=', $to.' 23:59:59'))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('user_name', 'like', "%{$search}%")
                ->orWhere('entity_label', 'like', "%{$search}%")))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->perPage());

        return ApiResponse::success([
            'items' => AuditLogResource::collection($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ], 'Log audit.');
    }
}
