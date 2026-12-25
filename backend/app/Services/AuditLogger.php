<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * AuditLogger::record('room_status_changed', $staff, $room, ['from' => 'active', 'to' => 'maintenance']);
 *
 * Never throws: a logging problem must not stop a booking or a login.
 * Call it AFTER a DB::transaction has finished, not inside one (a failed insert
 * would otherwise poison the transaction on PostgreSQL).
 */
class AuditLogger
{
    /** Never written to the log, even if passed by mistake. */
    private const REDACT = ['password', 'password_confirmation', 'current_password', 'token'];

    public static function record(string $action, ?User $actor = null, ?Model $subject = null, array $details = []): void
    {
        try {
            $details = Arr::except($details, self::REDACT);

            AuditLog::create([
                'actor_id' => $actor?->id,
                'actor_role' => $actor?->role,
                'action' => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'details' => $details ?: null,
                'ip_address' => request()?->ip(),
                'created_at' => Carbon::now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
