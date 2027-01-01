<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Models\Booking;
use App\Models\BookingCheckin;
use App\Models\BookingExtension;
use App\Models\IssueReport;
use App\Models\Room;
use App\Models\User;
use App\Models\WaitingList;
use App\Services\QR\BookingQrService;
use App\Services\RoomProblems;
use App\Services\WaitingListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The staff front desk: dashboard data, check-in/out, walk-ins, rooms, extensions, reports. */
class StaffDeskController extends Controller
{
    private const TZ = 'Asia/Kuala_Lumpur';

    private const MAX_WALK_IN_HOURS = 4;

    public function __construct(private BookingQrService $qr) {}

    /* ------------------------------------------------------------------
     | GET /api/staff/dashboard
     * ------------------------------------------------------------------ */
    public function dashboard(RoomProblems $problems): JsonResponse
    {
        $appTz = config('app.timezone');
        $dayStart = Carbon::now(self::TZ)->startOfDay();
        $dayEnd = $dayStart->copy()->endOfDay();

        $bookings = Booking::with(['room', 'user', 'checkins.checkInStaff:id,name', 'checkins.checkOutStaff:id,name'])
            ->overlapping($dayStart->copy()->setTimezone($appTz), $dayEnd->copy()->setTimezone($appTz))
            ->orderBy('start_at')->orderBy('id')
            ->get();

        $rooms = Room::orderBy('room_code')->get();

        $waitlist = WaitingList::with('user:id,name')
            ->whereIn('status', WaitingList::ACTIVE_STATUSES)
            ->orderBy('joined_at')->orderBy('id')
            ->limit(100)->get();

        $extensions = BookingExtension::with(['booking.room', 'booking.user'])
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderByDesc('id')
            ->limit(50)->get();

                $reports = IssueReport::with(['room:id,room_code,room_name', 'user:id,name', 'analysis'])
            ->orderByRaw("case when status = 'resolved' then 1 else 0 end")
            ->orderByDesc('id')
            ->limit(100)->get();

        return response()->json([
            'bookings' => $bookings->map(fn (Booking $b) => $this->row($b))->values(),
            'rooms' => $rooms->map(fn (Room $r) => [
                'id' => $r->id,
                'code' => $r->room_code,
                'name' => $r->room_name,
                'type' => ucfirst(str_replace('_', ' ', $r->room_type)),
                'capacity' => $r->capacity,
                'floor' => $r->location,
                'status' => $r->status,
            ])->values(),
            'waitlist' => $waitlist->map(function (WaitingList $w) {
                $start = $w->wanted_start->copy()->setTimezone(self::TZ);
                $end = $w->wanted_end->copy()->setTimezone(self::TZ);

                return [
                    'id' => $w->id,
                    'name' => $w->user?->name,
                    'type' => ucfirst(str_replace('_', ' ', $w->room_type)),
                    'party_size' => $w->party_size,
                    'date' => $start->format('Y-m-d'),
                    'time' => $start->format('H:i').'–'.$end->format('H:i'),
                    'status' => $w->status,
                ];
            })->values(),
            'extensions' => $extensions->map(fn (BookingExtension $x) => [
                'id' => $x->id,
                'booking_id' => $x->booking_id,
                'reference' => $x->booking?->reference,
                'student' => $x->booking?->user?->name,
                'room' => $x->booking?->room?->room_code,
                'current_end' => $x->booking?->end_at->copy()->setTimezone(self::TZ)->format('H:i'),
                'requested_end' => $x->requested_end_at->copy()->setTimezone(self::TZ)->format('H:i'),
                'requested_at' => $x->requested_at?->copy()->setTimezone(self::TZ)->format('j M, g:i A'),
                'extra_hours' => $x->status === 'pending' && $x->booking
                    ? (int) round($x->booking->end_at->diffInMinutes($x->requested_end_at, false) / 60)
                    : null,
                'too_late' => $x->status === 'pending' && $x->requested_end_at->lessThanOrEqualTo(now()),
                'status' => $x->status,
            ])->values(),
            'reports' => $reports->map(fn (IssueReport $r) => [
                'id' => $r->id,
                'reference' => 'RPT-'.str_pad((string) $r->id, 4, '0', STR_PAD_LEFT),
                'room' => $r->room?->room_code,
                'student' => $r->user?->name,
                'category' => $r->issue_category === 'wifi' ? 'Wi-Fi' : Str::headline($r->issue_category),
                // Category used by "Frequent issues" (AI/staff answer once trusted), for filtering the table
                'category_key' => $problems->categoryOf($r),
                'room_id' => $r->room_id,
                'description' => $r->description,
                'image_url' => $r->image_path ? Storage::disk('public')->url($r->image_path) : null,
                'status' => $r->status,
                 'ai' => $r->analysis ? [
                    'state' => $r->analysis->state,
                    'reason' => $r->analysis->review_reason,
                    'category' => $r->analysis->final_category ?? $r->analysis->ai_category,
                    'severity' => $r->analysis->final_severity ?? $r->analysis->ai_severity,
                    'summary' => $r->analysis->final_summary ?? $r->analysis->ai_summary,
                    'confidence' => $r->analysis->ai_confidence,
                ] : null,
            ])->values(),
        ]);
    }

    /* ------------------------------------------------------------------
     | POST /api/staff/bookings/lookup   { query: "BK-0012" | <QR token> }
     * ------------------------------------------------------------------ */
    public function lookup(Request $request): JsonResponse
    {
        $query = trim($request->validate(['query' => ['required', 'string', 'max:200']])['query']);

        $booking = $this->find($query);

        if (! $booking) {
            return response()->json(['message' => 'No booking found for that reference or QR code.'], 404);
        }

        return response()->json(['booking' => $this->row($booking)]);
    }

    /* ------------------------------------------------------------------
     | POST /api/staff/bookings/scan   { query: <QR token> | "BK-0012" }
     |
     | One step at the desk: a scanned QR checks the student in, and the
     | same QR scanned again checks them out. Expired codes are refused.
     * ------------------------------------------------------------------ */
    public function scan(Request $request): JsonResponse
    {
        $query = trim($request->validate(['query' => ['required', 'string', 'max:200']])['query']);
        $booking = $this->find($query);

        if (! $booking) {
            return response()->json([
                'message' => preg_match(BookingQrService::TOKEN_PATTERN, $query)
                    ? 'This QR code is not valid. It may be an old code: ask the student to open the QR again in My Bookings.'
                    : 'No booking found for that reference or QR code.',
                'result' => 'invalid',
            ], 404);
        }

        $state = $this->qr->state($booking);
        $action = match ($state) {
            'check_in' => 'checked_in',
            'check_out' => 'checked_out',
            default => null,
        };

        if (! $action) {
            $message = match ($state) {
                'not_yet_open' => 'Too early. Check-in opens at '
                    .$this->qr->checkInOpensAt($booking)->setTimezone(self::TZ)->format('H:i').'.',
                'used' => 'This student has already checked out.',
                default => $booking->status === Booking::STATUS_CONFIRMED
                    ? 'This QR code has expired: the student did not check in within '
                        .WaitingListService::CHECK_IN_GRACE_MINUTES.' minutes, so the booking is being cancelled.'
                    : 'This QR code is no longer valid (booking is '.str_replace('_', ' ', $booking->status).').',
            };

            return response()->json([
                'message' => $message,
                'result' => $state,
                'booking' => $this->row($booking),
            ], 422);
        }

        $error = $action === 'checked_in'
            ? $this->qr->checkIn($booking, $request->user())
            : $this->qr->checkOut($booking, $request->user());

        if ($error) {
            return response()->json(['message' => $error, 'result' => 'refused', 'booking' => $this->row($booking->fresh(['room', 'user']))], 422);
        }

        AuditLogger::record($action === 'checked_in' ? 'check_in' : 'check_out', $request->user(), $booking);
        $fresh = $booking->fresh(['room', 'user']);

        return response()->json([
            'result' => $action,
            'message' => ($fresh->user?->name ?? 'Student').($action === 'checked_in' ? ' is checked in to ' : ' is checked out of ')
                .($fresh->room?->room_name ?? 'the room').'.',
            'booking' => $this->row($fresh),
        ]);
    }

    /* ------------------------------------------------------------------
     | POST /api/staff/bookings/{booking}/check-in
     * ------------------------------------------------------------------ */
    public function checkIn(Request $request, Booking $booking): JsonResponse
    {
        if ($error = $this->qr->checkIn($booking, $request->user())) {
            return response()->json(['message' => $error], 422);
        }
        AuditLogger::record('check_in', $request->user(), $booking);
        return response()->json(['booking' => $this->row($booking->fresh(['room', 'user']))]);
    }

    /* ------------------------------------------------------------------
     | POST /api/staff/bookings/{booking}/check-out
     * ------------------------------------------------------------------ */
    public function checkOut(Request $request, Booking $booking): JsonResponse
    {
        if ($error = $this->qr->checkOut($booking, $request->user())) {
            return response()->json(['message' => $error], 422);
        }
         AuditLogger::record('check_out', $request->user(), $booking);
        return response()->json(['booking' => $this->row($booking->fresh(['room', 'user']))]);
    }

    /* ------------------------------------------------------------------
     | POST /api/staff/bookings/{booking}/no-show
     * ------------------------------------------------------------------ */
    public function noShow(Request $request, Booking $booking): JsonResponse
    {
        $now = Carbon::now();

        $error = DB::transaction(function () use ($booking, $now) {
            $b = Booking::whereKey($booking->id)->lockForUpdate()->first();

            if ($b->status !== Booking::STATUS_CONFIRMED) {
                return 'Only confirmed bookings can be marked as no-show.';
            }
            if ($now->lessThan($b->start_at->copy()->addMinutes(WaitingListService::CHECK_IN_GRACE_MINUTES))) {
                return 'A booking can only be marked as no-show after the 15-minute check-in grace period.';
            }

            $b->status = Booking::STATUS_NO_SHOW;
            $b->save();

            $b->loadMissing('room');
            \App\Models\UserNotification::create([
                'user_id' => $b->user_id,
                'message_type' => 'booking_no_show',
                'message' => "Library staff marked your booking for {$b->room?->room_name} as a no-show, so the room was released.",
                'delivered_at' => $now,
                'status' => 'sent',
            ]);

            return null;
        });

        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        Log::info('Booking marked as no-show by staff', [
            'booking_id' => $booking->id,
            'staff_id' => $request->user()->id,
        ]);

        // The freed room goes to the next student on the waiting list.
        app(WaitingListService::class)->offerFreeRooms();

        AuditLogger::record('no_show', $request->user(), $booking);

        return response()->json(['booking' => $this->row($booking->fresh(['room', 'user']))]);
    }

    /* ------------------------------------------------------------------
     | POST /api/staff/walk-ins   { matric, room_id, start: "HH:MM", end: "HH:MM" }
     * ------------------------------------------------------------------ */
    public function walkIn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'matric' => ['required', 'string', 'max:50'],
            'room_id' => ['required', 'integer', 'exists:rooms,id'],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i'],
        ]);

        $student = User::where('student_id', trim($data['matric']))->where('role', 'student')->first();
        if (! $student) {
            return response()->json(['message' => 'No student account has that matric number. They need to register first.'], 422);
        }

        $today = Carbon::now(self::TZ)->format('Y-m-d');
        $now = Carbon::now(self::TZ);
        $start = Carbon::createFromFormat('Y-m-d H:i', "{$today} {$data['start']}", self::TZ);
        $end = Carbon::createFromFormat('Y-m-d H:i', "{$today} {$data['end']}", self::TZ);

        if ($end->lessThanOrEqualTo($start)) {
            return response()->json(['message' => 'End time must be later than start time.'], 422);
        }
        if ($end->lessThanOrEqualTo($now)) {
            return response()->json(['message' => 'That time has already passed.'], 422);
        }
        if ($start->diffInMinutes($end) > self::MAX_WALK_IN_HOURS * 60) {
            return response()->json(['message' => 'A walk-in can be at most '.self::MAX_WALK_IN_HOURS.' hours.'], 422);
        }

        $appTz = config('app.timezone');
        $startDb = $start->copy()->setTimezone($appTz);
        $endDb = $end->copy()->setTimezone($appTz);

        $result = DB::transaction(function () use ($data, $student, $request, $start, $now, $startDb, $endDb) {
            // Lock the room so two walk-ins can't take the same slot.
            $room = Room::whereKey($data['room_id'])->lockForUpdate()->first();

            if ($room->status !== 'active') {
                return 'This room is under maintenance.';
            }
            if (Booking::active()->where('room_id', $room->id)->overlapping($startDb, $endDb)->exists()) {
                return 'That room is already booked for part of this time.';
            }

            // Already started = the student is here, so they are checked in straight away.
            $here = $start->lessThanOrEqualTo($now);

            $booking = Booking::create([
                'user_id' => $student->id,
                'room_id' => $room->id,
                'start_at' => $startDb,
                'end_at' => $endDb,
                'status' => $here ? Booking::STATUS_CHECKED_IN : Booking::STATUS_CONFIRMED,
            ]);

            if ($here) {
                BookingCheckin::create([
                    'booking_id' => $booking->id,
                    'checked_in_at' => Carbon::now(),
                    'checked_in_by' => $request->user()->id,
                ]);
            }

            return $booking;
        });

        if (is_string($result)) {
            return response()->json(['message' => $result], 422);
        }
        AuditLogger::record('walk_in_created', $request->user(), $result, ['student_user_id' => $student->id]);
        return response()->json(['booking' => $this->row($result->load(['room', 'user']))], 201);
    }

    /* ------------------------------------------------------------------
     | PATCH /api/staff/rooms/{room}/status   { status: active | maintenance }
     * ------------------------------------------------------------------ */
    public function setRoomStatus(Request $request, Room $room): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'maintenance'])]]);
        $from = $room->status;
        $room->status = $data['status'];
        $room->save();

        // A room back in use can serve students waiting for that room type.
        if ($data['status'] === 'active') {
            app(WaitingListService::class)->offerFreeRooms();
        }

        // Existing bookings are left alone; staff are told how many students to contact.
        $affected = $data['status'] === 'maintenance'
            ? Booking::where('room_id', $room->id)
                ->whereIn('status', [Booking::STATUS_HELD, Booking::STATUS_CONFIRMED])
                ->where('end_at', '>', Carbon::now())
                ->count()
            : 0;

        AuditLogger::record('room_status_changed', $request->user(), $room, ['from' => $from, 'to' => $room->status]);
        return response()->json([
            'room' => ['id' => $room->id, 'status' => $room->status],
            'affected_bookings' => $affected,
        ]);
    }

    /* ------------------------------------------------------------------
     | POST /api/staff/waitlist/process   run the no-show / offer check right now
     * ------------------------------------------------------------------ */
    public function processWaitlist(WaitingListService $service): JsonResponse
    {
        return response()->json(['result' => $service->process()]);
    }

    /* ------------------------------------------------------------------
     | PATCH /api/staff/extensions/{extension}/decision   { decision: approved | rejected, reason? }
     |
     | Students ask for more time in My Bookings (BookingExtensionController);
     | staff decide here. Approving re-checks priority: the room must still be
     | free and nobody on the waiting list may want that time. The student gets
     | a notification (bell + email) either way.
     * ------------------------------------------------------------------ */
    public function decideExtension(Request $request, int $extension): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $outcome = DB::transaction(function () use ($extension, $data) {
            $ext = BookingExtension::whereKey($extension)->lockForUpdate()->first();

            if (! $ext) {
                return [404, 'Extension request not found.'];
            }
            if ($ext->status !== 'pending') {
                return [409, 'This request has already been decided.'];
            }

            $booking = Booking::with('room')->whereKey($ext->booking_id)->lockForUpdate()->first();

            if ($data['decision'] === 'approved') {
                if (! $booking || ! in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN], true)) {
                    return [422, 'That booking is no longer active.'];
                }
                if ($ext->requested_end_at->lessThanOrEqualTo($booking->end_at)) {
                    return [422, 'The requested end time is not later than the current end time.'];
                }
                if ($ext->requested_end_at->lessThanOrEqualTo(now())) {
                    return [422, 'Too late: the extra time asked for has already passed. Reject this request.'];
                }
                if ($booking->room?->status !== 'active') {
                    return [422, 'The room is under maintenance.'];
                }

                // Same room locked, so two approvals can't hand out the same hour.
                Room::whereKey($booking->room_id)->lockForUpdate()->first();
                $blocker = BookingExtensionController::blocker($booking, $booking->end_at->copy(), $ext->requested_end_at->copy());
                if ($blocker) {
                    return [422, 'Cannot approve: '.lcfirst($blocker)];
                }

                $booking->end_at = $ext->requested_end_at;
                $booking->save();
            }

            $ext->status = $data['decision'];
            $ext->save();

            if ($booking) {
                $this->notifyExtensionDecision($booking, $ext, $data['reason'] ?? null);
            }

            return null;
        });

        if ($outcome) {
            return response()->json(['message' => $outcome[1]], $outcome[0]);
        }
        AuditLogger::record('extension_'.$data['decision'], $request->user(), null, ['extension_id' => $extension]);
        return response()->json(['message' => 'Extension '.$data['decision'].'. The student has been notified.']);
    }

    private function notifyExtensionDecision(Booking $booking, BookingExtension $ext, ?string $reason): void
    {
        $room = $booking->room?->room_name ?? 'your room';
        $approved = $ext->status === BookingExtension::STATUS_APPROVED;

        $message = $approved
            ? "Your extension for {$room} was approved. Your booking now ends at ".BookingExtensionController::time($booking->end_at).'.'
            : "Your extension request for {$room} was not approved. Please finish by ".BookingExtensionController::time($booking->end_at).'.'
                .($reason ? ' Reason: '.trim($reason) : '');

        \App\Models\UserNotification::create([
            'user_id' => $booking->user_id,
            'message_type' => $approved ? 'extension_approved' : 'extension_rejected',
            'message' => $message,
            'delivered_at' => now(),
            'status' => 'sent',
        ]);
    }

    /* ------------------------------------------------------------------
     | PATCH /api/staff/reports/{report}/status   { status }
     * ------------------------------------------------------------------ */
    public function setReportStatus(Request $request, IssueReport $report): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['submitted', 'in_progress', 'resolved'])],
            // Optional message for the student, e.g. "The router was replaced."
            'note' => ['nullable', 'string', 'max:300'],
        ], [
            'note.max' => 'Keep the note under 300 characters.',
        ]);
        $from = $report->status;

        $report->status = $data['status'];
        $report->save();

        AuditLogger::record('report_status_changed', $request->user(), $report, ['from' => $from, 'to' => $report->status]);

        $notified = $from !== $report->status && $this->notifyReportUpdate($report, $data['note'] ?? null);

        return response()->json([
            'report' => ['id' => $report->id, 'status' => $report->status],
            'notified' => $notified,
        ]);
    }

    /**
     * Tell the student their report is being worked on / has been fixed.
     * Moving a report back to "submitted" sends nothing.
     */
    private function notifyReportUpdate(IssueReport $report, ?string $note): bool
    {
        if (! in_array($report->status, [IssueReport::STATUS_IN_PROGRESS, IssueReport::STATUS_RESOLVED], true)) {
            return false;
        }

        $report->loadMissing('room:id,room_name');
        $problem = strtolower(Str::headline($report->issue_category));
        $problem = $problem === 'wifi' ? 'Wi-Fi' : $problem;
        $room = $report->room?->room_name ?? 'the room';
        $reference = 'RPT-'.str_pad((string) $report->id, 4, '0', STR_PAD_LEFT);

        $message = $report->status === IssueReport::STATUS_RESOLVED
            ? "Your {$problem} report for {$room} ({$reference}) has been fixed. Thank you for letting us know."
            : "Library staff are now working on your {$problem} report for {$room} ({$reference}).";

        $note = trim(preg_replace('/\s+/', ' ', strip_tags((string) $note)));
        if ($note !== '') {
            $message .= ' Note from staff: '.$note;
        }

        \App\Models\UserNotification::create([
            'user_id' => $report->user_id,
            'message_type' => $report->status === IssueReport::STATUS_RESOLVED ? 'report_resolved' : 'report_in_progress',
            'message' => $message,
            'delivered_at' => now(),
            'status' => 'sent',
        ]);

        return true;
    }

    /* ================================================================== */

    /** A booking from a reference (BK-0012) or a scanned QR token. */
    private function find(string $query): ?Booking
    {
        if (preg_match('/^BK-?(\d+)$/i', $query, $match)) {
            return Booking::with(['room', 'user'])->find((int) $match[1]);
        }

        // The student's QR holds a random token; only its hash is stored.
        return $this->qr->findByToken($query);
    }

    private function row(Booking $b): array
    {
        $start = $b->start_at->copy()->setTimezone(self::TZ);
        $end = $b->end_at->copy()->setTimezone(self::TZ);

        return [
            'id' => $b->id,
            'reference' => $b->reference,
            'student' => $b->user?->name,
            'matric' => $b->user?->student_id,
            'room_code' => $b->room?->room_code,
            'room_name' => $b->room?->room_name,
            'date' => $start->format('Y-m-d'),
            'start_time' => $start->format('H:i'),
            'end_time' => $end->format('H:i'),
            'status' => $b->status,
            'qr_state' => $this->qr->state($b),
            'check_in_deadline' => $this->qr->checkInDeadline($b)->setTimezone(self::TZ)->format('H:i'),
            'is_closure' => $b->user?->role === 'staff',
            ...$this->qr->keyRecord($b),
        ];
    }
}