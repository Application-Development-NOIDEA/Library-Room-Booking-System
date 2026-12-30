<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\AuditLogReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/staff/audit-logs — an authenticated, paginated audit ledger. */
class StaffAuditLogController extends Controller
{
    public function __invoke(Request $request, AuditLogReader $reader): JsonResponse
    {
        $rules = [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'action' => ['nullable', 'string', 'max:60', 'regex:/^[a-zA-Z0-9_]+$/'],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ];
        if ($request->filled('from')) {
            $rules['to'][] = 'after_or_equal:from';
        }

        $filters = $request->validate($rules);
        $page = (int) ($filters['page'] ?? 1);
        $logs = $reader->ordered($filters)->paginate(10, AuditLogReader::COLUMNS, 'page', $page);

        return response()->json([
            'records' => $logs->getCollection()->map(fn (AuditLog $log) => $reader->record($log))->values(),
            'page' => $logs->currentPage(),
            'last_page' => $logs->lastPage(),
            'total' => $logs->total(),
            'first_item' => $logs->firstItem(),
            'last_item' => $logs->lastItem(),
            'stats' => $reader->stats(),
            'actions' => $reader->actionOptions(),
        ])->header('Cache-Control', 'no-store');
    }
}
