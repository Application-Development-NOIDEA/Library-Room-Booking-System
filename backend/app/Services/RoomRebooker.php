<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\IssueReport;
use App\Models\Room;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * When a room has an urgent problem, staff close it and the students booked there
 * are moved to a similar free room at the same time (or told it was cancelled
 * when no similar room is free).
 *
 * "Similar" = same room type, active, at least the same capacity, free for the
 * whole booking. Rooms with fewer open problem reports and the closest size win.
 */
class RoomRebooker
{
    private const TZ = 'Asia/Kuala_Lumpur';

    /**
     * What would happen, without changing anything.
     *
     * @return array{room: Room, moves: list<array{booking: Booking, to: ?Room}>, in_room: Collection<int, Booking>}
     */
    public function plan(Room $room): array
    {
        $bookings = $this->upcoming($room);
        $taken = []; // room_id => [[start, end], ...] already given to another moved booking

        $moves = $bookings->map(function (Booking $booking) use ($room, &$taken) {
            $to = $this->alternative($room, $booking, $taken);
            if ($to) {
                $taken[$to->id][] = [$booking->start_at, $booking->end_at];
            }

            return ['booking' => $booking, 'to' => $to];
        })->values()->all();

        $inRoom = Booking::with('user')
            ->where('room_id', $room->id)
            ->where('status', Booking::STATUS_CHECKED_IN)
            ->where('end_at', '>', now())
            ->get();

        return ['room' => $room, 'moves' => $moves, 'in_room' => $inRoom];
    }

    /**
     * Close the room (maintenance) and move or cancel every upcoming booking.
     *
     * @return array{moved: list<Booking>, cancelled: list<Booking>, in_room: int}
     */
    public function apply(Room $room, ?string $problem = null, ?string $note = null): array
    {
        $result = DB::transaction(function () use ($room, $problem, $note) {
            // Lock the room and its look-alikes so nobody books them while we move people.
            $room = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            Room::where('room_type', $room->room_type)->lockForUpdate()->get();

            $room->status = 'maintenance';
            $room->save();

            $plan = $this->plan($room);
            $moved = [];
            $cancelled = [];
            $why = $problem ? "{$room->room_name} has an urgent problem ({$problem})" : "{$room->room_name} has an urgent problem";
            $extra = $note ? ' Note from staff: '.$note : '';

            foreach ($plan['moves'] as ['booking' => $booking, 'to' => $to]) {
                $when = $this->when($booking);

                if ($to) {
                    $booking->room_id = $to->id;
                    $booking->save();
                    $moved[] = $booking->setRelation('room', $to);

                    $this->tell($booking->user_id, 'booking_changed_by_staff',
                        "{$why}, so we moved your booking on {$when} to {$to->room_name}. "
                        .'Same time, and your QR code still works.'.$extra);
                } else {
                    $booking->status = Booking::STATUS_CANCELLED;
                    $booking->save();
                    $cancelled[] = $booking;

                    $this->tell($booking->user_id, 'booking_cancelled_by_staff',
                        "{$why}, so your booking on {$when} was cancelled. No similar room was free at that time. "
                        .'Please book another time or join the waiting list. Sorry for the trouble.'.$extra);
                }
            }

            return ['moved' => $moved, 'cancelled' => $cancelled, 'in_room' => $plan['in_room']->count()];
        });

        // Cancelled slots elsewhere don't change, but a cancelled booking frees nothing useful
        // (the room is closed); still let the waiting list re-check other rooms.
        if ($result['cancelled']) {
            app(WaitingListService::class)->offerFreeRooms();
        }

        return $result;
    }

    /** Confirmed student bookings in this room that have not ended. */
    private function upcoming(Room $room): Collection
    {
        return Booking::with('user')
            ->where('room_id', $room->id)
            ->where('status', Booking::STATUS_CONFIRMED)
            ->where('end_at', '>', now())
            ->whereNotIn('user_id', User::where('role', 'staff')->select('id')) // not room closures
            ->orderBy('start_at')
            ->get();
    }

    /** The best similar room that is free for the whole booking, or null. */
    private function alternative(Room $closed, Booking $booking, array $taken): ?Room
    {
        $openReports = IssueReport::where('status', '!=', IssueReport::STATUS_RESOLVED)
            ->selectRaw('room_id, count(*) as open_count')
            ->groupBy('room_id')
            ->pluck('open_count', 'room_id');

        return Room::where('room_type', $closed->room_type)
            ->where('status', 'active')
            ->whereKeyNot($closed->id)
            ->where('capacity', '>=', (int) $closed->capacity)
            ->whereNotIn('id', Booking::active()->overlapping($booking->start_at, $booking->end_at)->select('room_id'))
            ->get()
            ->reject(fn (Room $r) => collect($taken[$r->id] ?? [])
                ->contains(fn ($slot) => $slot[0] < $booking->end_at && $slot[1] > $booking->start_at))
            ->sortBy([
                fn (Room $a, Room $b) => ($openReports[$a->id] ?? 0) <=> ($openReports[$b->id] ?? 0),
                fn (Room $a, Room $b) => $a->capacity <=> $b->capacity,
                fn (Room $a, Room $b) => strnatcmp($a->room_code, $b->room_code),
            ])
            ->first();
    }

    private function tell(int $userId, string $type, string $message): void
    {
        UserNotification::create([
            'user_id' => $userId,
            'message_type' => $type,
            'message' => $message,
            'delivered_at' => now(),
            'status' => 'sent',
        ]);
    }

    public function when(Booking $booking): string
    {
        $start = $booking->start_at->copy()->setTimezone(self::TZ);

        return $start->format('D j M, g:i A').' – '.$booking->end_at->copy()->setTimezone(self::TZ)->format('g:i A');
    }
}
