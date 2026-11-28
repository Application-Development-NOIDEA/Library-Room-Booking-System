<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Room;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Staff "Usage Reports": how the rooms are used over a period.
 *
 *   GET /api/staff/usage?from=2026-11-01&to=2026-11-30&type=discussion
 *
 * Counts bookings that START in the period (Malaysia days, both included).
 * Room closures made by staff are left out. Occupancy = booked hours divided by
 * open hours (active rooms x 14 h a day, 8 AM - 10 PM).
 */
class UsageReportController extends Controller
{
    private const TZ = 'Asia/Kuala_Lumpur';

    private const OPEN_HOUR = 8;

    private const CLOSE_HOUR = 22;

    public const MAX_DAYS = 92;

    /** Bookings that took (or will take) the room. */
    private const USED = [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN, Booking::STATUS_CHECKED_OUT];

    private const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    public function __invoke(Request $request): JsonResponse
    {
        $today = Carbon::now(self::TZ)->toDateString();

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'type' => ['nullable', 'string', 'max:30'],
        ], ['to.after_or_equal' => 'The end date must be on or after the start date.']);

        $from = Carbon::parse($data['from'] ?? Carbon::parse($today)->subDays(29)->toDateString(), self::TZ)->startOfDay();
        $to = Carbon::parse($data['to'] ?? $today, self::TZ)->endOfDay();
        $days = (int) round($from->diffInDays($to->copy()->startOfDay())) + 1;

        if ($days > self::MAX_DAYS) {
            return response()->json(['message' => 'Choose a period of '.self::MAX_DAYS.' days or less.'], 422);
        }

        $type = $data['type'] ?? null;
        if ($type !== null && ! array_key_exists($type, RoomController::GROUPS)) {
            return response()->json(['message' => 'Unknown room type.'], 422);
        }

        $rooms = Room::when($type, fn ($q) => $q->where('room_type', $type))->get();
        $staffIds = User::where('role', 'staff')->pluck('id');

        $bookings = Booking::whereIn('room_id', $rooms->pluck('id'))
            ->whereNotIn('user_id', $staffIds) // leave out room closures
            ->where('start_at', '>=', $from->copy()->utc())
            ->where('start_at', '<=', $to->copy()->utc())
            ->get(['id', 'user_id', 'room_id', 'start_at', 'end_at', 'status']);

        $roomsById = $rooms->keyBy('id');
        $hoursOf = fn (Booking $b) => max(0, $b->start_at->diffInMinutes($b->end_at, false)) / 60;
        $used = $bookings->whereIn('status', self::USED);

        $openHoursPerRoom = $days * (self::CLOSE_HOUR - self::OPEN_HOUR);

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
            'type' => $type,
            'totals' => $this->totals($bookings, $used, $hoursOf, $rooms, $openHoursPerRoom),
            'daily' => $this->daily($bookings, $from, $days),
            'by_hour' => $this->byHour($used),
            'by_weekday' => $this->byWeekday($used),
            'by_type' => $this->byType($bookings, $rooms, $roomsById, $hoursOf, $openHoursPerRoom),
            'top_rooms' => $this->topRooms($bookings, $roomsById, $hoursOf, $openHoursPerRoom),
        ]);
    }

    /* ------------------------------------------------------------------ */

    private function totals(Collection $all, Collection $used, \Closure $hoursOf, Collection $rooms, int $openHoursPerRoom): array
    {
        $hours = round($used->sum($hoursOf), 1);
        $openHours = $rooms->where('status', 'active')->count() * $openHoursPerRoom;
        $started = $all->whereIn('status', [Booking::STATUS_CHECKED_IN, Booking::STATUS_CHECKED_OUT, Booking::STATUS_NO_SHOW])->count();
        $noShows = $all->where('status', Booking::STATUS_NO_SHOW)->count();
        $cancelled = $all->where('status', Booking::STATUS_CANCELLED)->count();

        return [
            'bookings' => $all->count(),
            'used_bookings' => $used->count(),
            'hours' => $hours,
            'occupancy' => $openHours > 0 ? round($hours / $openHours * 100, 1) : 0,
            'no_shows' => $noShows,
            'no_show_rate' => $started > 0 ? round($noShows / $started * 100, 1) : 0,
            'cancelled' => $cancelled,
            'cancel_rate' => $all->count() > 0 ? round($cancelled / $all->count() * 100, 1) : 0,
            'students' => $all->pluck('user_id')->unique()->count(),
            'avg_hours' => $used->count() > 0 ? round($hours / $used->count(), 1) : 0,
        ];
    }

    private function daily(Collection $all, Carbon $from, int $days): array
    {
        $counts = $all->countBy(fn (Booking $b) => $b->start_at->copy()->setTimezone(self::TZ)->toDateString());

        return collect(range(0, $days - 1))->map(function ($i) use ($from, $counts) {
            $date = $from->copy()->addDays($i)->toDateString();

            return ['date' => $date, 'bookings' => (int) ($counts[$date] ?? 0)];
        })->all();
    }

    /** How many bookings were running in each opening hour (8 AM ... 9 PM). */
    private function byHour(Collection $used): array
    {
        $counts = array_fill(self::OPEN_HOUR, self::CLOSE_HOUR - self::OPEN_HOUR, 0);

        foreach ($used as $b) {
            $start = $b->start_at->copy()->setTimezone(self::TZ);
            $end = $b->end_at->copy()->setTimezone(self::TZ);
            for ($h = self::OPEN_HOUR; $h < self::CLOSE_HOUR; $h++) {
                $slotStart = $start->copy()->setTime($h, 0);
                if ($start->lessThan($slotStart->copy()->addHour()) && $end->greaterThan($slotStart)) {
                    $counts[$h]++;
                }
            }
        }

        return collect($counts)->map(fn ($n, $h) => ['hour' => $h, 'bookings' => $n])->values()->all();
    }

    private function byWeekday(Collection $used): array
    {
        $counts = $used->countBy(fn (Booking $b) => $b->start_at->copy()->setTimezone(self::TZ)->dayOfWeekIso);

        return collect(range(1, 7))->map(fn ($d) => [
            'day' => self::WEEKDAYS[$d - 1],
            'bookings' => (int) ($counts[$d] ?? 0),
        ])->all();
    }

    private function byType(Collection $all, Collection $rooms, Collection $roomsById, \Closure $hoursOf, int $openHoursPerRoom): array
    {
        return $rooms->groupBy('room_type')->map(function (Collection $typeRooms, string $type) use ($all, $hoursOf, $openHoursPerRoom) {
            $mine = $all->whereIn('room_id', $typeRooms->pluck('id'));
            $hours = round($mine->whereIn('status', self::USED)->sum($hoursOf), 1);
            $open = $typeRooms->where('status', 'active')->count() * $openHoursPerRoom;

            return [
                'type' => $type,
                'label' => RoomController::GROUPS[$type]['name'] ?? $type,
                'rooms' => $typeRooms->count(),
                'bookings' => $mine->count(),
                'hours' => $hours,
                'occupancy' => $open > 0 ? round($hours / $open * 100, 1) : 0,
                'no_shows' => $mine->where('status', Booking::STATUS_NO_SHOW)->count(),
                'cancelled' => $mine->where('status', Booking::STATUS_CANCELLED)->count(),
            ];
        })->sortByDesc('hours')->values()->all();
    }

    private function topRooms(Collection $all, Collection $roomsById, \Closure $hoursOf, int $openHoursPerRoom): array
    {
        return $all->groupBy('room_id')->map(function (Collection $mine, $roomId) use ($roomsById, $hoursOf, $openHoursPerRoom) {
            $room = $roomsById->get($roomId);
            $hours = round($mine->whereIn('status', self::USED)->sum($hoursOf), 1);

            return [
                'room_code' => $room?->room_code,
                'room_name' => $room?->room_name,
                'bookings' => $mine->count(),
                'hours' => $hours,
                'occupancy' => round($hours / $openHoursPerRoom * 100, 1),
                'no_shows' => $mine->where('status', Booking::STATUS_NO_SHOW)->count(),
            ];
        })->sortByDesc('hours')->take(8)->values()->all();
    }
}