<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\IssueReport;
use App\Models\Room;
use App\Services\AuditLogger;
use App\Services\RoomProblems;
use App\Services\RoomRebooker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Urgent issue -> close the room and move the students booked there.
 *
 *   GET  /api/staff/rooms/{room}/rebook-preview   who is booked and where they would go
 *   POST /api/staff/rooms/{room}/close-and-rebook { report_id?, note? }
 */
class StaffRoomRebookController extends Controller
{
    public function __construct(private RoomRebooker $rebooker) {}

    public function preview(Room $room): JsonResponse
    {
        $plan = $this->rebooker->plan($room);

        $moves = collect($plan['moves'])->map(fn ($m) => [
            'booking_id' => $m['booking']->id,
            'reference' => $m['booking']->reference,
            'student' => $m['booking']->user?->name,
            'when' => $this->rebooker->when($m['booking']),
            'to' => $m['to'] ? ['id' => $m['to']->id, 'code' => $m['to']->room_code, 'name' => $m['to']->room_name] : null,
        ])->values();

        return response()->json([
            'room' => ['id' => $room->id, 'code' => $room->room_code, 'name' => $room->room_name, 'status' => $room->status],
            'moves' => $moves,
            'in_room' => $plan['in_room']->map(fn (Booking $b) => [
                'reference' => $b->reference,
                'student' => $b->user?->name,
                'when' => $this->rebooker->when($b),
            ])->values(),
            'summary' => [
                'move' => $moves->whereNotNull('to')->count(),
                'cancel' => $moves->whereNull('to')->count(),
                'in_room' => $plan['in_room']->count(),
            ],
        ]);
    }

    public function apply(Request $request, Room $room, RoomProblems $problems): JsonResponse
    {
        $data = $request->validate([
            'report_id' => ['nullable', 'integer', 'exists:issue_reports,id'],
            'note' => ['nullable', 'string', 'max:300'],
        ], [
            'note.max' => 'Keep the note under 300 characters.',
        ]);

        // Describe the problem from the report, e.g. "power" -> "a power problem"
        $problem = null;
        if (! empty($data['report_id'])) {
            $report = IssueReport::with('analysis')->find($data['report_id']);
            if ($report && (int) $report->room_id === (int) $room->id) {
                $category = $problems->categoryOf($report);
                $problem = $category === 'wifi' ? 'Wi-Fi' : str_replace('_', ' ', $category);
            }
        }

        $note = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($data['note'] ?? ''))));
        $result = $this->rebooker->apply($room, $problem, $note !== '' ? $note : null);

        $moved = count($result['moved']);
        $cancelled = count($result['cancelled']);

        AuditLogger::record('room_closed_and_rebooked', $request->user(), $room, [
            'report_id' => $data['report_id'] ?? null,
            'moved' => $moved,
            'cancelled' => $cancelled,
            'in_room' => $result['in_room'],
        ]);

        $parts = ["{$room->room_name} is now under maintenance."];
        $parts[] = $moved || $cancelled
            ? "{$moved} booking".($moved === 1 ? '' : 's').' moved, '.$cancelled.' cancelled. Every student has been told.'
            : 'No upcoming bookings needed moving.';
        if ($result['in_room']) {
            $parts[] = "{$result['in_room']} student".($result['in_room'] === 1 ? ' is' : 's are').' in the room now; help them at the desk.';
        }

        return response()->json([
            'message' => implode(' ', $parts),
            'moved' => $moved,
            'cancelled' => $cancelled,
            'in_room' => $result['in_room'],
        ]);
    }
}
