<?php

namespace App\Http\Controllers;

use App\Models\AiReportSummary;
use App\Models\IssueReport;
use App\Models\IssueReportAnalysis;
use App\Services\RoomProblems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * GET /api/staff/issue-insights?days=30
 *
 * KAN-40: frequent facility issues by room and category (room x category counts + hotspots).
 * KAN-42: numbers for the staff dashboard widgets + the latest AI summary.
 *
 * Categories use the AI's / staff's answer once it is trusted, otherwise the student's
 * (same rule as RoomProblems). Resolved reports still count towards "frequent".
 */
class StaffIssueInsightsController extends Controller
{
    private const TZ = 'Asia/Kuala_Lumpur';

    public const PERIODS = [7, 30, 90];

    /** Same problem in the same room this many times = a hotspot. */
    public const HOTSPOT_MIN = 2;

    public function __invoke(Request $request, RoomProblems $problems): JsonResponse
    {
        $days = (int) ($request->validate([
            'days' => ['nullable', 'integer', Rule::in(self::PERIODS)],
        ])['days'] ?? 30);

        $today = Carbon::now(self::TZ)->startOfDay();
        $from = $today->copy()->subDays($days - 1);

        $reports = IssueReport::with(['room:id,room_code,room_name', 'analysis'])
            ->where('created_at', '>=', $from->copy()->setTimezone(config('app.timezone')))
            ->orderByDesc('created_at')
            ->get()
            ->filter(fn (IssueReport $r) => $r->room !== null)
            ->map(fn (IssueReport $r) => [
                'room_id' => (int) $r->room_id,
                'room_code' => $r->room->room_code,
                'room_name' => $r->room->room_name,
                'category' => $problems->categoryOf($r),
                'open' => $r->status !== IssueReport::STATUS_RESOLVED,
                'high' => $problems->severityOf($r) === 'high',
                'created_at' => $r->created_at,
            ]);

        $latest = AiReportSummary::orderByDesc('generated_at')->orderByDesc('id')->first();

        return response()->json([
            'days' => $days,
            'from' => $from->toDateString(),
            'to' => $today->toDateString(),
            'widgets' => $this->widgets($today),
            'total' => $reports->count(),
            'categories' => $this->categories($reports),
            'rooms' => $this->rooms($reports),
            'hotspots' => $this->hotspots($reports),
            'latest_summary' => $latest ? app(StaffReportSummaryController::class)->payload($latest) : null,
        ]);
    }

    /** Dashboard numbers (all time, not limited to the period). */
    private function widgets(Carbon $today): array
    {
        $appTz = config('app.timezone');
        $open = IssueReport::where('status', '!=', IssueReport::STATUS_RESOLVED);

        return [
            'open' => (clone $open)->count(),
            'in_progress' => IssueReport::where('status', IssueReport::STATUS_IN_PROGRESS)->count(),
            'new_today' => IssueReport::where('created_at', '>=', $today->copy()->setTimezone($appTz))->count(),
            'new_week' => IssueReport::where('created_at', '>=', $today->copy()->subDays(6)->setTimezone($appTz))->count(),
            'needs_review' => IssueReportAnalysis::where('state', IssueReportAnalysis::STATE_NEEDS_REVIEW)->count(),
            'urgent_open' => (clone $open)->whereHas('analysis', fn ($q) => $q
                ->where('state', '!=', IssueReportAnalysis::STATE_NEEDS_REVIEW)
                ->whereRaw('coalesce(final_severity, ai_severity) = ?', ['high']))
                ->count(),
        ];
    }

    private function categories(Collection $reports): array
    {
        return $reports->groupBy('category')
            ->map(fn (Collection $g, string $category) => [
                'category' => $category,
                'label' => $this->label($category),
                'count' => $g->count(),
                'open' => $g->where('open', true)->count(),
            ])
            ->sortBy([['count', 'desc'], ['category', 'asc']])
            ->values()->all();
    }

    /** One row per room: total, open, and a count per category (for the heatmap). */
    private function rooms(Collection $reports): array
    {
        return $reports->groupBy('room_id')
            ->map(fn (Collection $g) => [
                'room_id' => $g->first()['room_id'],
                'room_code' => $g->first()['room_code'],
                'room_name' => $g->first()['room_name'],
                'total' => $g->count(),
                'open' => $g->where('open', true)->count(),
                'counts' => $g->countBy('category')->all(),
            ])
            ->sortBy([['total', 'desc'], ['room_code', 'asc']])
            ->values()->all();
    }

    /** Same problem in the same room at least HOTSPOT_MIN times, most serious first. */
    private function hotspots(Collection $reports): array
    {
        return $reports->groupBy(fn ($r) => $r['room_id'].'|'.$r['category'])
            ->filter(fn (Collection $g) => $g->count() >= self::HOTSPOT_MIN)
            ->map(fn (Collection $g) => [
                'room_id' => $g->first()['room_id'],
                'room_code' => $g->first()['room_code'],
                'room_name' => $g->first()['room_name'],
                'category' => $g->first()['category'],
                'label' => $this->label($g->first()['category']),
                'count' => $g->count(),
                'open' => $g->where('open', true)->count(),
                'urgent' => $g->contains(fn ($r) => $r['open'] && $r['high']),
                'last_reported' => $g->max('created_at')?->copy()->setTimezone(self::TZ)->toDateString(),
            ])
            ->sortBy([['urgent', 'desc'], ['open', 'desc'], ['count', 'desc'], ['last_reported', 'desc']])
            ->values()->take(10)->all();
    }

    private function label(string $category): string
    {
        return $category === 'wifi' ? 'Wi-Fi' : ucfirst(str_replace('_', ' ', $category));
    }
}
