<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\WaitingList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Request Extension (frontend: My Bookings). Staff approve it (frontend: staff Extensions tab).
 *
 *   POST /api/bookings/{booking}/extend   { hours: 1 | 2 }
 *
 * A student can ask in the last 15 minutes of their booking, as long as it
 * still ends before the library closes. The request is then checked against
 * priority, and refused straight away (no need to bother staff) when:
 *  - someone has booked the same room for that time,
 *  - students on the waiting list want that room type at that time
 *    (people in the queue come first), or
 *  - the student has another booking at that time.
 * Otherwise it waits as "pending" until staff approve or reject it
 * (StaffDeskController::decideExtension), and the student is notified.
 * Every request is saved in booking_extensions.
 */
class BookingExtensionController extends Controller
{
    private const TZ = 'Asia/Kuala_Lumpur';

    public const HOURS = [1, 2];

    /** Requests are accepted only in the last 15 minutes of a booking. */
    public const REQUEST_WINDOW_MINUTES = 15;

    public function store(Request $request, Booking $booking): JsonResponse
    {
        if ((int) $booking->user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'This booking does not belong to you.'], 403);
        }

        $data = $request->validate(
            ['hours' => ['required', 'integer', 'in:'.implode(',', self::HOURS)]],
            ['hours.in' => 'You can extend by 1 or 2 hours.']
        );
        $hours = (int) $data['hours'];

        if (! in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN], true)) {
            return $this->fail('Only confirmed or checked-in bookings can be extended.');
        }

        $now = Carbon::now()->setTimezone(config('app.timezone'));
        if ($booking->end_at->lessThanOrEqualTo($now)) {
            return $this->fail('This booking has already ended.');
        }

        $opensAt = $booking->end_at->copy()->subMinutes(self::REQUEST_WINDOW_MINUTES);
        if ($now->lessThan($opensAt)) {
            return $this->fail('You can request an extension in the last '.self::REQUEST_WINDOW_MINUTES
                .' minutes of your booking (from '.self::time($opensAt).').');
        }

        if (BookingExtension::where('booking_id', $booking->id)->where('status', BookingExtension::STATUS_PENDING)->exists()) {
            return $this->fail('You have already asked for more time. The library staff will reply soon.', 409);
        }

        $oldEnd = $booking->end_at->copy();
        $newEnd = $oldEnd->copy()->addHours($hours);

        $closing = $oldEnd->copy()->setTimezone(self::TZ)->setTime(BookingController::CLOSE_HOUR, 0);
        if ($newEnd->greaterThan($closing)) {
            return $this->fail('The library closes at '.$closing->format('g:i A')
                .', so this booking can only be extended until then.');
        }

        // Priority first: if the time is already taken or wanted, refuse now.
        $blocker = self::blocker($booking, $oldEnd, $newEnd);

        $extension = BookingExtension::create([
            'booking_id' => $booking->id,
            'requested_end_at' => $newEnd,
            'status' => $blocker ? BookingExtension::STATUS_REJECTED : BookingExtension::STATUS_PENDING,
            'requested_at' => $now,
        ]);

        return response()->json([
            'message' => $blocker
                ?? 'Request sent! The library staff will approve or reject it soon, and you will get a notification. Until then, your booking still ends at '.self::time($oldEnd).'.',
            'extension' => [
                'id' => $extension->id,
                'status' => $extension->status,
                'requested_end_time' => self::time($newEnd, 'H:i'),
            ],
            'booking' => BookingController::payload($booking->fresh('room')),
        ], $blocker ? 409 : 202);
    }

    /**
     * Why this booking can NOT run on from $from to $to, or null if it can.
     * Used when the student asks, and again when staff approve.
     */
    public static function blocker(Booking $booking, Carbon $from, Carbon $to): ?string
    {
        $booking->loadMissing('room');
        $room = $booking->room;

        $clash = Booking::active()
            ->where('room_id', $booking->room_id)
            ->whereKeyNot($booking->id)
            ->overlapping($from, $to)
            ->orderBy('start_at')
            ->first();
        if ($clash) {
            return "Someone has booked {$room?->room_name} from ".self::time($clash->start_at).", so it can't be extended.";
        }

        $queueWaiting = WaitingList::active()
            ->where('room_type', $room?->room_type)
            ->where(fn ($q) => $q->whereNull('room_id')->orWhere('room_id', $booking->room_id))
            ->where('wanted_start', '<', $to)
            ->where('wanted_end', '>', $from)
            ->exists();
        if ($queueWaiting) {
            return 'Other students are on the waiting list for this time, so the room goes to them first.';
        }

        $ownClash = Booking::active()
            ->where('user_id', $booking->user_id)
            ->whereKeyNot($booking->id)
            ->overlapping($from, $to)
            ->exists();
        if ($ownClash) {
            return 'You have another booking at that time.';
        }

        return null;
    }

    public static function time(Carbon $time, string $format = 'g:i A'): string
    {
        return $time->copy()->setTimezone(self::TZ)->format($format);
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}