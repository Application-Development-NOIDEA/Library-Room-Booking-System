<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\IssueReport;
use App\Models\Room;
use App\Models\User;
use App\Services\AuditLogReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LibraryChatController extends Controller
{
    private const TZ = 'Asia/Kuala_Lumpur';

    public function student(Request $request): JsonResponse
    {
        $message = $this->message($request);

        if ($this->isAuditQuestion($message)) {
            return response()->json(['message' => 'Audit logs are available only to library staff. I can help with rooms and your own bookings.'], 403);
        }

        if (preg_match('/\b(?:cancel|cancellation|extend|extension|report an issue|check in|check out|qr)\b/', $message)) {
            return $this->publicAnswer($message, false);
        }

        if (preg_match('/\b(my (?:next |upcoming )?(?:bookings?|reservations?)|next booking|tempahan saya)\b/', $message)) {
            return $this->nextBooking($request->user());
        }

        return $this->publicAnswer($message, false);
    }

    public function staff(Request $request, AuditLogReader $auditLogs): JsonResponse
    {
        $message = $this->message($request);

        if ($this->isAuditQuestion($message)) {
            return $this->auditAnswer($message, $auditLogs);
        }

        if (preg_match('/\b(?:pending extensions?|extension requests?|extensions? pending)\b/', $message)) {
            $count = BookingExtension::where('status', BookingExtension::STATUS_PENDING)->count();

            return $this->reply("There are {$count} pending extension requests. Open Extensions to review them.", 'Live · Booking extensions');
        }

        if (preg_match('/\b(?:pending|open|unresolved|outstanding|submitted)\b.*\b(?:reports?|issues?)\b|\b(?:reports?|issues?)\b.*\b(?:pending|open|unresolved|outstanding)\b/', $message)) {
            $count = IssueReport::whereIn('status', [IssueReport::STATUS_SUBMITTED, IssueReport::STATUS_IN_PROGRESS])->count();

            return $this->reply("There are {$count} unresolved issue reports. Open Issue Reports to review them.", 'Live · Issue reports');
        }

        return $this->publicAnswer($message, true);
    }

    private function message(Request $request): string
    {
        return $this->normalize($request->validate(['message' => ['required', 'string', 'max:500']])['message']);
    }

    private function normalize(string $value): string
    {
        $value = preg_replace('/[^a-z0-9]+/u', ' ', Str::lower($value));
        // Treat DISC-01, DISC 1 and Discussion Room 1 consistently.
        $value = preg_replace('/\b0+(?=\d)/', '', $value);

        return trim($value);
    }

    private function isAuditQuestion(string $message): bool
    {
        return (bool) preg_match('/\b(?:audit(?:s)?|logs?|activity history|recent activity|latest activity|show more|login history|login attempts?|failed logins?|login failures?|successful logins?|locked accounts?|lockouts?|(?:logins?|check ins?|check outs?) (?:today|yesterday)|security events?|who (?:changed|checked|approved|rejected)|(?:check in|check out) (?:activities|activity|events?|records?)|(?:today|yesterday)(?: s)? activities|(?:summary|summari[sz]e)\b.*\b(?:activity|activities|events))\b/', $message);
    }

    private function auditAnswer(string $message, AuditLogReader $reader): JsonResponse
    {
        $filters = [];
        $period = 'all dates';
        if (preg_match('/\b(?:yesterday|semalam)\b/', $message)) {
            $date = now(self::TZ)->subDay()->toDateString();
            $filters = ['from' => $date, 'to' => $date];
            $period = 'yesterday';
        } elseif (preg_match('/\b(?:today|hari ini)\b/', $message)) {
            $filters = $reader->today();
            $period = 'today';
        }

        $action = match (true) {
            (bool) preg_match('/\b(?:failed logins?|failed sign ins?|login failures?|login failed|wrong passwords?)\b/', $message) => 'login_failed',
            (bool) preg_match('/\b(?:locked (?:accounts?|logins?)|login locked|lockouts?)\b/', $message) => 'login_locked',
            (bool) preg_match('/\b(?:successful logins?|login success)\b/', $message) => 'login',
            (bool) preg_match('/\b(?:room status|changed (?:the )?room status)\b/', $message) => 'room_status_changed',
            (bool) preg_match('/\bcheck in\b.*\bcheck out\b|\bcheck out\b.*\bcheck in\b/', $message) => 'check_in_out',
            (bool) preg_match('/\b(?:check in|checked in|checkin)\b/', $message) => 'check_in',
            (bool) preg_match('/\b(?:check out|checked out|checkout)\b/', $message) => 'check_out',
            (bool) preg_match('/\b(?:no shows?|no show)\b/', $message) => 'no_show',
            (bool) preg_match('/\bwalk ins?\b/', $message) => 'walk_in_created',
            (bool) preg_match('/\bextension decisions?\b/', $message) => 'extension_decisions',
            (bool) preg_match('/\b(?:report status|issue status)\b/', $message) => 'report_status_changed',
            (bool) preg_match('/\b(?:login|sign in|log in)\b/', $message) => 'login_activity',
            default => null,
        };
        if ($action !== null) {
            $filters['action'] = $action;
        }

        $navigate = [
            'type' => 'open_audit_logs',
            'label' => $filters ? 'View matching audit logs' : 'View all audit logs',
            'filters' => (object) $filters,
        ];
        $source = 'Live · Audit logs · Staff only';
        $count = $reader->query($filters)->count();
        $label = $action ? $reader->actionLabel($action) : 'Recorded audit events';

        if (preg_match('/\b(?:summary|summari[sz]e|overview)\b/', $message)) {
            $groups = $reader->query($filters)->selectRaw('action, COUNT(*) AS event_count')
                ->groupBy('action')->orderByDesc('event_count')->orderBy('action')->limit(10)->get();
            $lines = $groups->map(fn (AuditLog $row): string => $reader->actionLabel($row->action).': '.$row->event_count)->implode("\n");
            $remaining = $count - (int) $groups->sum('event_count');
            if ($remaining > 0) {
                $lines .= "\nOther actions: {$remaining}";
            }

            return $this->reply("Audit summary ({$period})\nTotal recorded events: {$count}".($lines !== '' ? "\n\n".$lines : ''), $source, $navigate);
        }

        if (preg_match('/\b(?:how many|count|total|number of)\b/', $message)) {
            return $this->reply("{$label} ({$period}): {$count}.", $source, $navigate);
        }

        if (preg_match('/\b(?:all|every|entire|full|more)\b/', $message)) {
            $text = "{$count} matching audit records ({$period}).";
            if (! $filters) {
                $todayCount = $reader->query($reader->today())->count();
                $text .= "\n{$todayCount} recorded today.";
            }

            return $this->reply($text."\nOpen the Audit Logs dashboard to browse every matching record, 10 per page.", $source, $navigate);
        }

        $limit = preg_match('/\b(?:latest|last|recent|show)\s+(\d+)\b/', $message, $matches)
            ? max(1, min(10, (int) $matches[1]))
            : (preg_match('/\b(?:logs|entries|events|history|activities|attempts|logins)\b/', $message) ? 5 : 1);

        $logs = $reader->ordered($filters)->limit($limit)->get(AuditLogReader::COLUMNS);

        if ($logs->isEmpty()) {
            return $this->reply('No matching audit records have been recorded yet.', $source, $navigate);
        }

        $rows = $logs->map(function (AuditLog $log) use ($reader): string {
            $row = $reader->record($log);
            $actor = $row['actor_name'];
            $role = $row['actor_role'] ? " ({$row['actor_role']})" : '';
            $subject = $row['subject_type'] && $row['subject_id'] ? " · {$row['subject_type']} #{$row['subject_id']}" : '';
            $change = $row['change'] ? "\n".$row['change'] : '';
            $time = $log->created_at?->copy()->setTimezone(self::TZ)->format('d M Y, g:i A') ?? 'Time not recorded';

            return "#{$log->id} · ".$row['action_label']."\n{$actor}{$role}{$subject}{$change}\n{$time} MYT";
        })->implode("\n\n");

        return $this->reply("Showing {$logs->count()} of {$count} matching audit records ({$period}), newest first:\n\n".$rows, $source, $navigate);
    }

    private function nextBooking(User $user): JsonResponse
    {
        $booking = Booking::query()->active()->with('room:id,room_name')
            ->where('user_id', $user->id)->where('end_at', '>', now())
            ->orderBy('start_at')->orderBy('id')->first();

        if (! $booking) {
            return $this->reply('You have no current or upcoming bookings. Browse Rooms to reserve a space.', 'Live · Your bookings');
        }

        $start = $booking->start_at->copy()->setTimezone(self::TZ)->format('d M, g:i A');
        $end = $booking->end_at->copy()->setTimezone(self::TZ)->format('d M, g:i A');

        return $this->reply("Your next booking is {$booking->reference} for ".($booking->room?->room_name ?? 'your room').".\n{$start} – {$end} MYT\nStatus: ".Str::headline($booking->status).'.', 'Live · Your bookings');
    }

    private function publicAnswer(string $message, bool $staff): JsonResponse
    {
        if (! $staff && preg_match('/\b(?:cancel|cancellation)\b/', $message)) {
            return $this->reply('Open My Bookings, select an upcoming reservation, and choose Cancel Booking if it is available. Confirm the cancellation. Once a booking has started, contact the library desk.');
        }

        if (! $staff && preg_match('/\b(?:extend|extension|longer)\b/', $message)) {
            return $this->reply('Open My Bookings during the last 15 minutes of an eligible booking. Select the extension option and submit your request for staff review.');
        }

        if (preg_match('/\b(?:available|availability|free rooms?|rooms? free|empty rooms?|bilik kosong)\b/', $message)) {
            return $this->availability($message);
        }

        if (preg_match('/\b(?:where|location|located|floor|level|capacity|seats|lokasi|tingkat|mana|room|carrel|seminar|viewing|discussion|disc|isl|lounge|lobby|exhibition)\b/', $message)
            && ! preg_match('/\b(?:how (?:do|can|to)|cara)\b/', $message)) {
            return $this->roomAnswer($message);
        }

        if (preg_match('/\b(?:check in|check out|qr|checkin|checkout)\b/', $message)) {
            return $this->reply($staff
                ? 'Open QR / Check-in Desk and scan the student’s booking QR or enter their booking reference. Follow the status shown by the system.'
                : 'Open My Bookings, select your booking and show its QR code to library staff at the desk. Staff will scan it to check you in or out.');
        }

        if (preg_match('/\b(?:report|issue|broken|problem)\b/', $message)) {
            return $this->reply($staff
                ? 'Open Issue Reports to review reported room problems and update their status.'
                : 'Open Report an Issue, choose your booking, select the issue category, and describe the problem. Add a photo if available.');
        }

        if (preg_match('/\b(?:waiting list|waitlist|queue)\b/', $message)) {
            return $this->reply($staff
                ? 'Open Waiting List to see the queue and process available rooms.'
                : 'If your desired time is fully booked, join the Waiting List from the booking page. Check Waiting List for an offer and accept it before it expires.');
        }

        if (preg_match('/\b(?:book|booking|reserve|reservation|tempah)\b/', $message)) {
            return $this->reply($staff
                ? 'Open Reservations to view and manage bookings.'
                : 'Open Browse Rooms, choose a bookable room type, pick a date and available time, then confirm your booking. View the confirmation in My Bookings.');
        }

        return $this->reply($staff
            ? 'I can retrieve audit records, count failed logins, summarize today’s activities, check available rooms, and review pending task counts. Try one of those questions.'
            : 'I can help find room locations and current availability, check your next booking, and explain how to book, check in or report an issue. Try asking “Where is DISC-01?”');
    }

    private function rooms(string $message): Collection
    {
        $rooms = Room::query()->whereIn('room_type', array_keys(RoomController::GROUPS))
            ->orderBy('room_code')->get(['id', 'room_name', 'room_code', 'room_type', 'location', 'capacity', 'status']);

        $matches = $rooms->filter(function (Room $room) use ($message): bool {
            foreach ([$room->room_code, $room->room_name] as $name) {
                if ($name && str_contains(" {$message} ", ' '.$this->normalize($name).' ')) {
                    return true;
                }
            }

            return false;
        });

        if ($matches->isNotEmpty()) {
            return $matches;
        }

        $types = [
            'carrel' => 'carrel(?:s| rooms?)?',
            'discussion' => 'discussion(?: rooms?)?',
            'seminar' => 'seminar(?: room)?',
            'viewing' => 'viewing(?: room)?',
            'lab' => 'lab(?:oratory)?|isl',
            'study_24h' => '24 hour study(?: room)?|study 24h',
            'lobby' => 'lobby|foyer',
            'lounge' => 'lounge',
            'exhibition' => 'exhibition',
        ];

        foreach ($types as $type => $pattern) {
            if (preg_match('/\b(?:'.$pattern.')\b/', $message)) {
                // A specified room number which does not exist must not match the whole category.
                if (preg_match('/\b(?:'.$pattern.')\s+\d+\b/', $message)) {
                    return collect();
                }

                return $rooms->where('room_type', $type);
            }
        }

        return collect();
    }

    private function roomAnswer(string $message): JsonResponse
    {
        $rooms = $this->rooms($message);

        if ($rooms->isEmpty()) {
            return $this->reply('I could not find that room. Try its full name or code, for example “DISC-01” or “Carrel 5”.', 'Live · Room catalog');
        }

        $lines = $rooms->take(6)->map(function (Room $room): string {
            $location = $room->location ?: 'Location not recorded — ask at the library desk';
            $capacity = $room->capacity > 0 ? " · Capacity: {$room->capacity}" : '';
            $status = $room->status !== 'active' ? ' · Currently closed' : '';

            return "{$room->room_name} ({$room->room_code})\n{$location}{$capacity}{$status}";
        })->implode("\n\n");

        $suffix = $rooms->count() > 6 ? "\n\nShowing 6 of {$rooms->count()} matching rooms. Ask for a specific room code to narrow your search." : '';

        return $this->reply($lines.$suffix, 'Live · Room catalog');
    }

    private function availability(string $message): JsonResponse
    {
        if (preg_match('/\b(?:tomorrow|next week|tonight|later|at \d|on \d)\b/', $message)) {
            return $this->reply('I can check current availability only. Use Browse Rooms or Reservations to check your requested date and time.');
        }

        $rooms = $this->rooms($message);

        if ($rooms->isEmpty()) {
            if (preg_match('/\b(?:disc(?:ussion)?(?: rooms?)?|carrel(?: rooms?)?|seminar(?: room)?)\s+\d+\b/', $message)
                || ! preg_match('/\b(?:available|free|empty) rooms?\b|\brooms? (?:are |is )?(?:available|free)\b|\broom availability\b|\bbilik kosong\b/', $message)) {
                return $this->reply('Which room are you asking about? Try “Is DISC-01 available?” or “Available rooms”.');
            }

            $rooms = Room::query()->whereIn('room_type', array_keys(array_filter(RoomController::GROUPS, fn (array $group): bool => $group['bookable'])))
                ->where('status', 'active')->orderBy('room_code')->get(['id', 'room_name', 'room_code', 'room_type', 'status']);
        }

        $bookable = $rooms->filter(fn (Room $room): bool => RoomController::GROUPS[$room->room_type]['bookable'] ?? false);
        if ($rooms->isNotEmpty() && $bookable->isEmpty()) {
            return $this->reply('That is a non-bookable library space. The system does not track live seating there; ask the library desk for availability.', 'Live · Room catalog');
        }

        $rooms = $bookable;
        $now = now();
        $busyIds = Booking::query()->active()->whereIn('room_id', $rooms->pluck('id'))
            ->where('start_at', '<=', $now)->where('end_at', '>', $now)->pluck('room_id');
        $free = $rooms->filter(fn (Room $room): bool => $room->status === 'active' && ! $busyIds->contains($room->id));

        if ($rooms->count() === 1) {
            $room = $rooms->first();
            $status = $room->status !== 'active' ? 'currently closed' : ($free->isNotEmpty() ? 'currently free' : 'currently occupied');

            return $this->reply("{$room->room_name} ({$room->room_code}) is {$status} in the booking system. Availability can change; confirm your slot before visiting.", 'Live · Rooms & bookings');
        }

        $names = $free->take(8)->pluck('room_code')->implode(', ');
        $text = "{$free->count()} of {$rooms->count()} matching rooms are currently free.";
        if ($names !== '') {
            $text .= "\nExamples: {$names}.";
        }

        return $this->reply($text."\nFree means no active reservation right now, not guaranteed physical vacancy.", 'Live · Rooms & bookings');
    }

    private function reply(string $reply, ?string $source = null, ?array $action = null): JsonResponse
    {
        return response()->json(['reply' => $reply, 'source' => $source, 'action' => $action])->header('Cache-Control', 'no-store');
    }
}
