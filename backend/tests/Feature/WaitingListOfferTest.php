<?php

use App\Models\Booking;
use App\Models\Room;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WaitingList;
use App\Models\WaitingListOffer;
use App\Services\WaitingListService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/*
 | KAN-32: every way a room is freed offers it to the next ELIGIBLE student in the queue.
 | Clock: Monday 16 Nov 2026 in Malaysia. Two discussion rooms, both booked 10:00-12:00.
 */
beforeEach(function () {
    woAt('09:00');
    Room::insert([
        ['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'DISC-02', 'room_name' => 'Discussion Room 2', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function woAt(string $time, string $day = '2026-11-16'): void
{
    Carbon::setTestNow(Carbon::parse("$day $time", 'Asia/Kuala_Lumpur')->utc());
}

function woUser(string $name, string $role = 'student'): User
{
    $user = User::create(['name' => $name, 'email' => uniqid('wo').'@graduate.utm.my', 'password' => 'Password123']);
    $user->role = $role;
    $user->save();

    return $user;
}

function woBooking(User $user, string $room, string $start, string $end, string $status = 'confirmed', string $day = '2026-11-16'): Booking
{
    return Booking::create([
        'user_id' => $user->id,
        'room_id' => Room::where('room_code', $room)->value('id'),
        'start_at' => Carbon::parse("$day $start", 'Asia/Kuala_Lumpur')->utc(),
        'end_at' => Carbon::parse("$day $end", 'Asia/Kuala_Lumpur')->utc(),
        'status' => $status,
    ]);
}

/** Join the 10:00-12:00 discussion queue; earlier calls are earlier in line. */
function woQueue(User $user, int $minutesAgo): WaitingList
{
    return WaitingList::create([
        'user_id' => $user->id,
        'room_type' => 'discussion',
        'wanted_start' => Carbon::parse('2026-11-16 10:00', 'Asia/Kuala_Lumpur')->utc(),
        'wanted_end' => Carbon::parse('2026-11-16 12:00', 'Asia/Kuala_Lumpur')->utc(),
        'party_size' => 2,
        'joined_at' => now()->subMinutes($minutesAgo),
        'status' => 'waiting',
    ]);
}

test('staff marking a no-show offers the room straight away and tells both students', function () {
    $late = woBooking(woUser('Late'), 'DISC-01', '10:00', '12:00');
    woBooking(woUser('Other'), 'DISC-02', '10:00', '12:00', 'checked_in');
    $aina = woUser('Aina');
    $entry = woQueue($aina, 30);

    woAt('10:05');
    Sanctum::actingAs(woUser('Staff', 'staff'));
    test()->postJson("/api/staff/bookings/{$late->id}/no-show")->assertStatus(422);
    expect($entry->fresh()->status)->toBe('waiting');
    expect($late->fresh()->status)->toBe('confirmed');

    woAt('10:15');
    test()->postJson("/api/staff/bookings/{$late->id}/no-show")->assertOk();
    test()->postJson("/api/staff/bookings/{$late->id}/no-show")->assertStatus(422);
    expect(app(WaitingListService::class)->process()['no_shows'])->toBe(0);
    expect(WaitingListOffer::count())->toBe(1);
    expect(UserNotification::where('message_type', 'waiting_list_offer')->count())->toBe(1);
    expect(UserNotification::where('message_type', 'booking_no_show')->count())->toBe(1);

    expect($entry->fresh()->status)->toBe('offered');
    expect(Booking::where('user_id', $aina->id)->sole()->status)->toBe('held');
    expect(UserNotification::where('user_id', $aina->id)->where('message_type', 'waiting_list_offer')->exists())->toBeTrue();
    expect(UserNotification::where('user_id', $late->user_id)->where('message_type', 'booking_no_show')->exists())->toBeTrue();
});

test('checking out early offers the rest of the slot to the queue', function () {
    $early = woBooking(woUser('Early'), 'DISC-01', '10:00', '12:00', 'checked_in');
    woBooking(woUser('Other'), 'DISC-02', '10:00', '12:00');
    $aina = woUser('Aina');
    $entry = woQueue($aina, 30);

    woAt('10:40');
    Sanctum::actingAs(woUser('Staff', 'staff'));
    test()->postJson("/api/staff/bookings/{$early->id}/check-out")->assertOk();

    expect($entry->fresh()->status)->toBe('offered');
    $held = Booking::where('user_id', $aina->id)->sole();
    expect($held->start_at->copy()->setTimezone('Asia/Kuala_Lumpur')->format('H:i'))->toBe('10:40');
    expect($held->end_at->copy()->setTimezone('Asia/Kuala_Lumpur')->format('H:i'))->toBe('12:00');
});

test('a room back from maintenance is offered to the queue', function () {
    $broken = Room::where('room_code', 'DISC-01')->first();
    $broken->update(['status' => 'maintenance']);
    woBooking(woUser('Other'), 'DISC-02', '10:00', '12:00');
    $entry = woQueue(woUser('Aina'), 30);

    Sanctum::actingAs(woUser('Staff', 'staff'));
    test()->patchJson("/api/staff/rooms/{$broken->id}/status", ['status' => 'active'])->assertOk();

    expect($entry->fresh()->status)->toBe('offered');
});

test('a student at the booking limit is skipped and the next eligible student gets the room', function () {
    $first = woBooking(woUser('Owner'), 'DISC-01', '10:00', '12:00');
    woBooking(woUser('Other'), 'DISC-02', '10:00', '12:00');

    $aina = woUser('Aina');           // first in line, but already has 3 upcoming bookings
    foreach (['2026-11-17', '2026-11-18', '2026-11-19'] as $day) {
        woBooking($aina, 'DISC-01', '14:00', '15:00', 'confirmed', $day);
    }
    $ainaEntry = woQueue($aina, 30);
    $benEntry = woQueue(woUser('Ben'), 10);

    Sanctum::actingAs($first->user);
    test()->postJson("/api/bookings/{$first->id}/cancel")->assertOk();

    expect($ainaEntry->fresh()->status)->toBe('waiting');
    expect($benEntry->fresh()->status)->toBe('offered');
});

test('the next student accepts the freed room and it becomes their confirmed booking', function () {
    $first = woBooking(woUser('Owner'), 'DISC-01', '10:00', '12:00');
    woBooking(woUser('Other'), 'DISC-02', '10:00', '12:00');
    $aina = woUser('Aina');
    $entry = woQueue($aina, 30);

    Sanctum::actingAs($first->user);
    test()->postJson("/api/bookings/{$first->id}/cancel")->assertOk();

    Sanctum::actingAs($aina);
    test()->postJson("/api/waiting-list/{$entry->id}/accept")->assertOk();

    expect($entry->fresh()->status)->toBe('fulfilled');
    expect(Booking::where('user_id', $aina->id)->sole()->status)->toBe('confirmed');
});

/* KAN-33: repeated release requests must not produce duplicate offers. */
test('KAN-33 cancellation triggers one offer even when retried', function (string $actor) {
    $first = woBooking(woUser('Owner'), 'DISC-01', '10:00', '12:00');
    woBooking(woUser('Other'), 'DISC-02', '10:00', '12:00');
    $firstEntry = woQueue(woUser('First queued'), 30);
    $secondEntry = woQueue(woUser('Second queued'), 10);
    $staff = woUser('Staff', 'staff');

    $url = $actor === 'staff'
        ? "/api/staff/bookings/{$first->id}/cancel"
        : "/api/bookings/{$first->id}/cancel";
    Sanctum::actingAs($actor === 'staff' ? $staff : $first->user);

    test()->postJson($url)->assertOk();
    expect($first->fresh()->status)->toBe('cancelled');
    expect($firstEntry->fresh()->status)->toBe('offered');
    expect($secondEntry->fresh()->status)->toBe('waiting');

    // Repeat the same request, then try through the other endpoint too.
    test()->postJson($url)->assertStatus(422);
    Sanctum::actingAs($actor === 'staff' ? $first->user : $staff);
    $otherUrl = $actor === 'staff'
        ? "/api/bookings/{$first->id}/cancel"
        : "/api/staff/bookings/{$first->id}/cancel";
    test()->postJson($otherUrl)->assertStatus(422);

    expect(app(WaitingListService::class)->process()['offers'])->toBe(0);
    expect(WaitingListOffer::count())->toBe(1);
    expect(Booking::where('status', 'held')->count())->toBe(1);
    expect(UserNotification::where('message_type', 'waiting_list_offer')->count())->toBe(1);
    expect(UserNotification::where('message_type', 'booking_cancelled_by_staff')->count())
        ->toBe($actor === 'staff' ? 1 : 0);
    expect(WaitingListOffer::first()->booking->room_id)->toBe($first->room_id);
})->with(['student', 'staff']);

test('KAN-33 scheduler releases a no-show once at the 15-minute boundary', function () {
    $late = woBooking(woUser('Late'), 'DISC-01', '10:00', '12:00');
    $onTime = woBooking(woUser('Other'), 'DISC-02', '10:00', '12:00', 'checked_in');
    $firstEntry = woQueue(woUser('First queued'), 30);
    $secondEntry = woQueue(woUser('Second queued'), 10);

    woAt('10:14');
    test()->artisan('waiting-list:process')
        ->expectsOutput('No-shows: 0 · Expired offers: 0 · Expired requests: 0 · New offers: 0')
        ->assertSuccessful();
    expect($late->fresh()->status)->toBe('confirmed');
    expect($firstEntry->fresh()->status)->toBe('waiting');

    woAt('10:15');
    test()->artisan('waiting-list:process')
        ->expectsOutput('No-shows: 1 · Expired offers: 0 · Expired requests: 0 · New offers: 1')
        ->assertSuccessful();
    expect($late->fresh()->status)->toBe('no_show');
    expect($onTime->fresh()->status)->toBe('checked_in');
    expect($firstEntry->fresh()->status)->toBe('offered');
    expect($secondEntry->fresh()->status)->toBe('waiting');

    woAt('10:16');
    test()->artisan('waiting-list:process')
        ->expectsOutput('No-shows: 0 · Expired offers: 0 · Expired requests: 0 · New offers: 0')
        ->assertSuccessful();
    Sanctum::actingAs(woUser('Staff', 'staff'));
    test()->postJson("/api/staff/bookings/{$late->id}/no-show")->assertStatus(422);

    expect(WaitingListOffer::count())->toBe(1);
    expect(WaitingListOffer::first()->booking->room_id)->toBe($late->room_id);
    expect(Booking::where('status', 'held')->count())->toBe(1);
    expect(UserNotification::where('message_type', 'booking_no_show')->count())->toBe(1);
    expect(UserNotification::where('message_type', 'waiting_list_offer')->count())->toBe(1);
});
