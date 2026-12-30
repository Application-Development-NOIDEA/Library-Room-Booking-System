<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Read-only audit queries shared by the staff dashboard and assistant. */
class AuditLogReader
{
    public const TZ = 'Asia/Kuala_Lumpur';

    public const COLUMNS = ['id', 'actor_id', 'actor_role', 'action', 'subject_type', 'subject_id', 'created_at', 'details'];

    private const GROUPS = [
        'login_activity' => ['login', 'login_failed', 'login_locked'],
        'check_in_out' => ['check_in', 'check_out'],
        'extension_decisions' => ['extension_approved', 'extension_rejected', 'extension_declined'],
    ];

    private const KNOWN_ACTIONS = [
        'login', 'login_failed', 'login_locked', 'check_in', 'check_out',
        'room_status_changed', 'no_show', 'walk_in_created', 'extension_approved',
        'extension_rejected', 'extension_declined', 'report_status_changed',
    ];

    /**
     * @param array{from?: string|null, to?: string|null, action?: string|null, search?: string|null} $filters
     * @return Builder<AuditLog>
     */
    public function query(array $filters = []): Builder
    {
        $query = AuditLog::query();

        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], self::TZ)->startOfDay()->utc());
        }

        if (! empty($filters['to'])) {
            $query->where('created_at', '<', Carbon::parse($filters['to'], self::TZ)->startOfDay()->addDay()->utc());
        }

        if (! empty($filters['action'])) {
            $action = $filters['action'];
            $query->whereIn('action', self::GROUPS[$action] ?? [$action]);
        }

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = $this->likePattern($search);
            $actionPattern = $this->likePattern(str_replace(' ', '_', $search));
            $numericId = ltrim($search, '#');

            $query->where(function (Builder $nested) use ($pattern, $actionPattern, $numericId) {
                $nested->whereRaw("LOWER(action) LIKE ? ESCAPE '!'", [$actionPattern])
                    ->orWhereRaw("LOWER(subject_type) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(actor_role) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('actor', fn (Builder $actor) => $actor->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern]));

                if (ctype_digit($numericId) && strlen($numericId) <= 18) {
                    $nested->orWhere('id', (int) $numericId)->orWhere('subject_id', (int) $numericId);
                }
            });
        }

        return $query;
    }

    /** @return Builder<AuditLog> */
    public function ordered(array $filters = []): Builder
    {
        return $this->query($filters)->with('actor:id,name')
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    public function today(): array
    {
        $date = now(self::TZ)->toDateString();

        return ['from' => $date, 'to' => $date];
    }

    /** @return array{total: int, today: int, failed_today: int} */
    public function stats(): array
    {
        $today = $this->today();

        return [
            'total' => $this->query()->count(),
            'today' => $this->query($today)->count(),
            'failed_today' => $this->query($today + ['action' => 'login_failed'])->count(),
        ];
    }

    public function actionOptions(): array
    {
        $recorded = AuditLog::query()->distinct()->orderBy('action')->limit(100)->pluck('action')->all();
        $keys = array_unique(array_merge(array_keys(self::GROUPS), self::KNOWN_ACTIONS, $recorded));

        return collect($keys)->map(fn (string $key): array => [
            'value' => $key,
            'label' => $this->actionLabel($key),
        ])->values()->all();
    }

    public function actionLabel(string $action): string
    {
        return match ($action) {
            'login_activity' => 'All login activity',
            'check_in_out' => 'Check-in and check-out',
            'extension_decisions' => 'All extension decisions',
            default => Str::headline($action),
        };
    }

    public function record(AuditLog $log): array
    {
        $details = is_array($log->details) ? $log->details : [];
        $subjectType = $log->subject_type;
        $subjectId = $log->subject_id;
        $change = null;

        // Expose only recognised status transitions, never arbitrary details or IP addresses.
        $statuses = match ($log->action) {
            'room_status_changed' => ['active', 'maintenance'],
            'report_status_changed' => ['submitted', 'in_progress', 'resolved'],
            default => [],
        };
        if (in_array($details['from'] ?? null, $statuses, true) && in_array($details['to'] ?? null, $statuses, true)) {
            $change = Str::headline($details['from']).' → '.Str::headline($details['to']);
        }
        if (! $subjectType && in_array($log->action, self::GROUPS['extension_decisions'], true)
            && is_int($details['extension_id'] ?? null) && $details['extension_id'] > 0) {
            $subjectType = 'BookingExtension';
            $subjectId = $details['extension_id'];
        }

        return [
            'id' => $log->id,
            'action' => $log->action,
            'action_label' => $this->actionLabel($log->action),
            'actor_name' => $log->actor?->name ?? 'Unknown actor',
            'actor_role' => $log->actor_role,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'change' => $change,
            'created_at' => $log->created_at?->copy()->utc()->toIso8601String(),
        ];
    }

    private function likePattern(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';
    }
}
