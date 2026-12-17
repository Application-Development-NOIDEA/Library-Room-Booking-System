<?php

use App\Models\Booking;
use App\Models\BookingExtension;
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
 | Queue fairness, offer expiry, competing claims and extension conflicts.
 |
 |   A. FIFO ordering
 |   B. Expired offers
 |   C. Competing claims
 |   D. A booked next slot (extension)
 |   E. Extension vs the queue
 |
 | Clock: Monday 16 Nov 2026, 07:00 in Malaysia (= 23:00 UTC the day before).
 | Two discussion rooms. Tests that need a single room put DISC-02 into maintenance.
 | All times below are Malaysian times on 16 Nov 2026.
 */
beforeEach(function () {
    qfClock('07:00');

    Room::insert([
        ['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'DISC-02', 'room_name' => 'Discussion Room 2', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

/* ---------------------------------------------------------------------
 | Helpers (all prefixed qf so they never clash with other test files)
 * --------------------------------------------------------------------- */

/** A Malaysian time on 16 Nov 2026, as the UTC instant the database stores. */
function qfAt(string $time): Carbon
{
    return Carbon::parse("2026-11-16 {$time}", 'Asia/Kuala_Lumpur')->utc();
}

function qfClock(string $time): void
{
    Carbon::setTestNow(qfAt($time));
}

function qfService(): WaitingListService
{
    return app(WaitingListService::class);
}

function qfStudent(string $name): User
{
    $user = User::create([
        'name' => $name,
        'email' => strtolower(str_replace(' ', '.', $name)).'@graduate.utm.my',
        'password' => 'Password123',
    ]);
    $user->role = 'student';
    $user->save();

    return $user;
}

/** Leave only Discussion Room 1 bookable. */
function qfOneRoom(): void
{
    Room::where('room_code', 'DISC-02')->update(['status' => 'maintenance']);
}

function qfBooking(User $user, string $roomCode, string $start, string $end, string $status = 'confirmed'): Booking
{
    return Booking::create([
        'user_id' => $user->id,
        'room_id' => Room::where('room_code', $roomCode)->value('id'),
        'start_at' => qfAt($start),
        'end_at' => qfAt($end),
        'status' => $status,
    ]);
}

/** A place in the queue for a discussion room, joined at a chosen time. */
function qfQueue(User $user, string $joined, string $start = '10:00', string $end = '12:00', array $extra = []): WaitingList
{
    return WaitingList::create(array_merge([
        'user_id' => $user->id,
        'room_type' => 'discussion',
        'room_id' => null,
        'wanted_start' => qfAt($start),
        'wanted_end' => qfAt($end),
        'party_size' => 1,
        'joined_at' => qfAt($joined),
        'status' => 'waiting',
    ], $extra));
}

/** The owner cancels their booking, which offers the room to the queue. */
function qfCancel(Booking $booking): void
{
    Sanctum::actingAs($booking->user);
    test()->postJson("/api/bookings/{$booking->id}/cancel")->assertOk();
}

function qfBook(array $overrides = [])
{
    return test()->postJson('/api/bookings', array_merge([
        'room_type' => 'discussion',
        'date' => '2026-11-16',
        'start_time' => '10:00',
        'duration' => 2,
    ], $overrides));
}

function qfExtend(Booking $booking, int $hours = 1)
{
    return test()->postJson("/api/bookings/{$booking->id}/extend", ['hours' => $hours]);
}

/** Staff approve the booking's pending extension, then we act as the student again. */
function qfApprove(Booking $booking): void
{
    $extension = BookingExtension::where('booking_id', $booking->id)
        ->where('status', 'pending')
        ->latest('id')
        ->firstOrFail();

    $staff = User::create([
        'name' => 'Staff',
        'email' => uniqid('staff').'@utm.my',
        'password' => 'Password123',
    ]);
    $staff->role = 'staff';
    $staff->save();

    Sanctum::actingAs($staff);
    test()->patchJson("/api/staff/extensions/{$extension->id}/decision", ['decision' => 'approved'])->assertOk();

    Sanctum::actingAs($booking->user);
}

/** The student asks and waits for staff (202), then staff approve. */
function qfExtendApproved(Booking $booking, int $hours = 1): void
{
    qfExtend($booking, $hours)
        ->assertStatus(202)
        ->assertJsonPath('extension.status', 'pending');

    expect(qfEndTime($booking))->toBe('12:00');   // nothing changes until staff decide

    qfApprove($booking);
}

function qfOfferedRoom(WaitingList $entry): ?string
{
    return WaitingListOffer::where('waiting_list_entry_id', $entry->id)->first()?->booking?->room?->room_code;
}

function qfEndTime(Booking $booking): string
{
    return $booking->fresh()->end_at->copy()->setTimezone('Asia/Kuala_Lumpur')->format('H:i');
}

/* =====================================================================
 | A. FIFO ordering
 * ===================================================================== */

test('the queue is served strictly in the order students joined', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');

    // Rows are created in a different order from the order students joined.
    $cara = qfQueue(qfStudent('Cara'), '07:05');
    $ben = qfQueue(qfStudent('Ben'), '07:01');
    $aina = qfQueue(qfStudent('Aina'), '07:03');

    qfCancel($owner);

    expect($ben->fresh()->status)->toBe('offered');
    expect($aina->fresh()->status)->toBe('waiting');
    expect($cara->fresh()->status)->toBe('waiting');

    // Ben declines: the room goes to the next in line, Aina.
    Sanctum::actingAs($ben->user);
    test()->postJson("/api/waiting-list/{$ben->id}/leave")->assertOk();

    expect($aina->fresh()->status)->toBe('offered');
    expect($cara->fresh()->status)->toBe('waiting');

    // Aina lets her offer run out: the room goes to Cara.
    qfClock('07:10');
    qfService()->process();

    expect($aina->fresh()->status)->toBe('expired');
    expect($cara->fresh()->status)->toBe('offered');
});

test('students who joined at the same moment are served by their id', function () {
    qfOneRoom();

    $first = qfQueue(qfStudent('First'), '07:02');
    $second = qfQueue(qfStudent('Second'), '07:02');

    expect(qfService()->position($first))->toBe(1);
    expect(qfService()->position($second))->toBe(2);

    qfService()->offerFreeRooms();

    expect($first->fresh()->status)->toBe('offered');
    expect($second->fresh()->status)->toBe('waiting');
});

test('queue positions follow join time, not the order rows were created', function () {
    qfOneRoom();
    qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');

    $cara = qfQueue(qfStudent('Cara'), '07:05');
    $ben = qfQueue(qfStudent('Ben'), '07:01');
    $aina = qfQueue(qfStudent('Aina'), '07:03');

    foreach ([[$ben, 1], [$aina, 2], [$cara, 3]] as [$entry, $position]) {
        Sanctum::actingAs($entry->user);

        test()->getJson('/api/waiting-list/mine')->assertOk()
            ->assertJsonPath('entries.0.position', $position)
            ->assertJsonPath('entries.0.line_size', 3);
    }
});

test('a student who already has a room is skipped but keeps their place', function () {
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');

    $aina = qfStudent('Aina');
    qfBooking($aina, 'DISC-02', '10:00', '12:00');   // Aina already has a room at that time

    $ainaEntry = qfQueue($aina, '07:01');
    $benEntry = qfQueue(qfStudent('Ben'), '07:02');

    qfCancel($owner);

    // Aina is first in line but cannot take a second room, so Ben gets it.
    expect($ainaEntry->fresh()->status)->toBe('waiting');
    expect($benEntry->fresh()->status)->toBe('offered');
    expect(qfOfferedRoom($benEntry))->toBe('DISC-01');

    // She hasn't lost her turn: nobody joined ahead of her.
    expect(qfService()->position($ainaEntry->fresh()))->toBe(1);
});

test('a request for another room type does not jump the queue', function () {
    Room::insert([
        ['room_code' => 'CARREL-01', 'room_name' => 'Carrel 1', 'room_type' => 'carrel', 'capacity' => 1, 'status' => 'active'],
    ]);
    qfBooking(qfStudent('Owner'), 'CARREL-01', '08:00', '12:00');   // the only carrel is taken

    // Joined first, but there is no carrel for them.
    $carrel = qfQueue(qfStudent('Carl'), '07:01', '08:00', '12:00', ['room_type' => 'carrel']);
    $discussion = qfQueue(qfStudent('Dina'), '07:02');

    expect(qfService()->offerFreeRooms())->toBe(1);

    expect($carrel->fresh()->status)->toBe('waiting');
    expect($discussion->fresh()->status)->toBe('offered');
    expect(qfOfferedRoom($discussion))->toBe('DISC-01');
});

/* =====================================================================
 | B. Expired offers
 * ===================================================================== */

test('an offer lasts exactly 10 minutes', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    qfQueue(qfStudent('Aina'), '07:00');

    qfCancel($owner);

    $offer = WaitingListOffer::first();
    expect($offer->expires_at->equalTo(qfAt('07:10')))->toBeTrue();

    qfClock('07:09');
    expect(qfService()->expireOffers())->toBe(0);
    expect($offer->fresh()->status)->toBe('pending');

    qfClock('07:10');
    expect(qfService()->expireOffers())->toBe(1);
    expect($offer->fresh()->status)->toBe('expired');
});

test('accepting in the last minute still works', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');

    qfCancel($owner);

    qfClock('07:09');
    Sanctum::actingAs($aina->user);
    test()->postJson("/api/waiting-list/{$aina->id}/accept")->assertOk()
        ->assertJsonPath('booking.status', 'confirmed')
        ->assertJsonPath('entry.status', 'fulfilled');

    expect(WaitingListOffer::first()->status)->toBe('accepted');
});

test('accepting after the offer expired is refused and the room moves on', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');
    $ben = qfQueue(qfStudent('Ben'), '07:02');

    qfCancel($owner);

    qfClock('07:10');
    Sanctum::actingAs($aina->user);
    test()->postJson("/api/waiting-list/{$aina->id}/accept")->assertStatus(409)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'expired'));

    expect($aina->fresh()->status)->toBe('expired');
    expect($ben->fresh()->status)->toBe('offered');
    expect(Booking::where('user_id', $aina->user_id)->value('status'))->toBe('cancelled');
    expect(Booking::where('user_id', $ben->user_id)->value('status'))->toBe('held');
});

test('an expired offer frees the room, tells the student and lets others book it', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');

    qfCancel($owner);
    expect(Booking::where('status', 'held')->count())->toBe(1);

    qfClock('07:10');
    qfService()->process();

    expect($aina->fresh()->status)->toBe('expired');
    expect(Booking::where('status', 'held')->count())->toBe(0);
    expect(Booking::active()->count())->toBe(0);
    expect(UserNotification::where('user_id', $aina->user_id)->where('message_type', 'waiting_list_offer_expired')->count())->toBe(1);

    // The room is really free again.
    Sanctum::actingAs(qfStudent('Carol'));
    qfBook()->assertCreated()->assertJsonPath('booking.room_name', 'Discussion Room 1');
});

test('expiry passes the room down the whole line, one student at a time', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');
    $ben = qfQueue(qfStudent('Ben'), '07:02');
    $cara = qfQueue(qfStudent('Cara'), '07:03');

    qfCancel($owner);
    expect($aina->fresh()->status)->toBe('offered');

    qfClock('07:10');
    expect(qfService()->process()['expired_offers'])->toBe(1);
    expect($aina->fresh()->status)->toBe('expired');
    expect($ben->fresh()->status)->toBe('offered');
    expect($cara->fresh()->status)->toBe('waiting');

    qfClock('07:20');
    expect(qfService()->process()['expired_offers'])->toBe(1);
    expect($ben->fresh()->status)->toBe('expired');
    expect($cara->fresh()->status)->toBe('offered');

    qfClock('07:30');
    expect(qfService()->process()['expired_offers'])->toBe(1);
    expect($cara->fresh()->status)->toBe('expired');

    // Nobody is left, nobody got the room twice, and the room is free.
    expect(WaitingList::where('status', 'waiting')->count())->toBe(0);
    expect(WaitingListOffer::where('status', 'expired')->count())->toBe(3);
    expect(Booking::active()->count())->toBe(0);
});

test('a request is only offered a room while it has more than 15 minutes left', function (string $time, string $expected) {
    qfOneRoom();
    $aina = qfQueue(qfStudent('Aina'), '07:00', '10:00', '12:00');   // wants 10:00 - 12:00

    qfClock($time);
    qfService()->process();

    expect($aina->fresh()->status)->toBe($expected);
    expect(Booking::count())->toBe($expected === 'offered' ? 1 : 0);
})->with([
    '16 minutes left: offered' => ['11:44', 'offered'],
    '15 minutes left: expired' => ['11:45', 'expired'],
]);

/* =====================================================================
 | C. Competing claims
 * ===================================================================== */

test('one free room is offered to one student only, however often the check runs', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');
    $ben = qfQueue(qfStudent('Ben'), '07:02');

    qfCancel($owner);

    qfService()->process();
    qfService()->process();
    qfService()->offerFreeRooms();

    expect(WaitingListOffer::count())->toBe(1);
    expect(Booking::where('status', 'held')->count())->toBe(1);
    expect(UserNotification::where('message_type', 'waiting_list_offer')->count())->toBe(1);
    expect($aina->fresh()->status)->toBe('offered');
    expect($ben->fresh()->status)->toBe('waiting');
});

test('two free rooms go to the first two students, one room each', function () {
    $owner1 = qfBooking(qfStudent('Owner One'), 'DISC-01', '10:00', '12:00');
    $owner2 = qfBooking(qfStudent('Owner Two'), 'DISC-02', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');
    $ben = qfQueue(qfStudent('Ben'), '07:02');
    $cara = qfQueue(qfStudent('Cara'), '07:03');

    qfCancel($owner1);
    expect($aina->fresh()->status)->toBe('offered');
    expect($ben->fresh()->status)->toBe('waiting');

    qfCancel($owner2);
    expect($ben->fresh()->status)->toBe('offered');
    expect($cara->fresh()->status)->toBe('waiting');

    expect(qfOfferedRoom($aina))->toBe('DISC-01');
    expect(qfOfferedRoom($ben))->toBe('DISC-02');
    expect(WaitingListOffer::count())->toBe(2);
});

test('a room held for an offer cannot be booked by someone else', function () {
    $owner1 = qfBooking(qfStudent('Owner One'), 'DISC-01', '10:00', '12:00');
    qfBooking(qfStudent('Owner Two'), 'DISC-02', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');

    qfCancel($owner1);
    expect($aina->fresh()->status)->toBe('offered');

    // Carol tries to take the room that is being held for Aina.
    Sanctum::actingAs(qfStudent('Carol'));
    qfBook()->assertStatus(409)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'taken'));
    expect(Booking::where('user_id', User::where('name', 'Carol')->value('id'))->count())->toBe(0);

    // Once Aina turns the room down, it is free for Carol.
    Sanctum::actingAs($aina->user);
    test()->postJson("/api/waiting-list/{$aina->id}/leave")->assertOk();

    Sanctum::actingAs(User::where('name', 'Carol')->first());
    qfBook()->assertCreated()->assertJsonPath('booking.room_name', 'Discussion Room 1');
});

test('an offer can only be accepted once, and only by the student it was made to', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');
    $ben = qfQueue(qfStudent('Ben'), '07:02');

    qfCancel($owner);
    qfClock('07:05');

    // Ben is still waiting: there is nothing for him to accept.
    Sanctum::actingAs($ben->user);
    test()->postJson("/api/waiting-list/{$ben->id}/accept")->assertStatus(409)
        ->assertJsonPath('message', 'There is no room waiting for you on this request.');

    // Ben cannot accept Aina's offer either.
    test()->postJson("/api/waiting-list/{$aina->id}/accept")->assertForbidden();

    // Aina accepts, and a second click does nothing.
    Sanctum::actingAs($aina->user);
    test()->postJson("/api/waiting-list/{$aina->id}/accept")->assertOk();
    test()->postJson("/api/waiting-list/{$aina->id}/accept")->assertStatus(409);

    expect(Booking::where('status', 'confirmed')->count())->toBe(1);
    expect(Booking::where('user_id', $ben->user_id)->count())->toBe(0);
    expect($ben->fresh()->status)->toBe('waiting');
});

test('a student cannot accept an offer when they have another booking at that time', function () {
    qfOneRoom();
    $owner = qfBooking(qfStudent('Owner'), 'DISC-01', '10:00', '12:00');
    $aina = qfQueue(qfStudent('Aina'), '07:01');

    qfCancel($owner);
    expect($aina->fresh()->status)->toBe('offered');

    // Aina gets another booking at the same time while the offer is open.
    qfBooking($aina->user, 'DISC-02', '10:00', '12:00');

    qfClock('07:05');
    Sanctum::actingAs($aina->user);
    test()->postJson("/api/waiting-list/{$aina->id}/accept")->assertStatus(409)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'another booking'));

    // The offer is untouched: she can still decline it, or it expires normally.
    expect($aina->fresh()->status)->toBe('offered');
    expect(Booking::where('status', 'held')->count())->toBe(1);
});

/* =====================================================================
 | D. A booked next slot (extension)
 |
 | Clock 11:50, so Aina's 10:00 - 12:00 booking is in its last 15 minutes.
 * ===================================================================== */

test('a room held for someone else in the next slot blocks the extension', function () {
    qfClock('11:50');
    $aina = qfStudent('Aina');
    $booking = qfBooking($aina, 'DISC-01', '10:00', '12:00', 'checked_in');
    qfBooking(qfStudent('Ben'), 'DISC-01', '12:00', '13:00', 'held');   // held for a queue offer

    Sanctum::actingAs($aina);
    qfExtend($booking)->assertStatus(409)
        ->assertJsonPath('extension.status', 'rejected')
        ->assertJsonPath('message', "Someone has booked Discussion Room 1 from 12:00 PM, so it can't be extended.");

    expect(qfEndTime($booking))->toBe('12:00');
});

test('a longer extension is refused when the next slot is booked, but a shorter one that fits is allowed', function () {
    qfClock('11:50');
    $aina = qfStudent('Aina');
    $booking = qfBooking($aina, 'DISC-01', '10:00', '12:00', 'checked_in');
    qfBooking(qfStudent('Ben'), 'DISC-01', '13:00', '14:00');          // the hour after the extra hour

    Sanctum::actingAs($aina);

    // 2 extra hours runs into Ben at 13:00, so it is refused straight away.
    qfExtend($booking, 2)->assertStatus(409)
        ->assertJsonPath('message', "Someone has booked Discussion Room 1 from 1:00 PM, so it can't be extended.");
    expect(qfEndTime($booking))->toBe('12:00');

    // 1 extra hour ends exactly when Ben starts, so it can go to staff and be approved.
    qfExtendApproved($booking, 1);
    expect(qfEndTime($booking))->toBe('13:00');

    expect(BookingExtension::where('status', 'rejected')->count())->toBe(1);
    expect(BookingExtension::where('status', 'approved')->count())->toBe(1);
});

test('a booking in another room does not block the extension', function () {
    qfClock('11:50');
    $aina = qfStudent('Aina');
    $booking = qfBooking($aina, 'DISC-01', '10:00', '12:00', 'checked_in');
    qfBooking(qfStudent('Ben'), 'DISC-02', '12:00', '13:00');

    Sanctum::actingAs($aina);
    qfExtendApproved($booking);

    expect(qfEndTime($booking))->toBe('13:00');
});

test('cancelled and no-show bookings in the next slot do not block the extension', function () {
    qfClock('11:50');
    $aina = qfStudent('Aina');
    $booking = qfBooking($aina, 'DISC-01', '10:00', '12:00', 'checked_in');
    qfBooking(qfStudent('Ben'), 'DISC-01', '12:00', '13:00', 'cancelled');
    qfBooking(qfStudent('Cara'), 'DISC-01', '13:00', '14:00', 'no_show');

    Sanctum::actingAs($aina);
    qfExtendApproved($booking, 2);

    expect(qfEndTime($booking))->toBe('14:00');
});

/* =====================================================================
 | E. Extension vs the queue
 * ===================================================================== */

test('only students really waiting for the extra time can block an extension', function (array $entry, bool $blocks) {
    qfClock('11:50');
    $aina = qfStudent('Aina');
    $booking = qfBooking($aina, 'DISC-01', '10:00', '12:00', 'checked_in');

    // Times in the dataset are Malaysian "HH:MM" strings, and rooms are given by code.
    foreach (['wanted_start', 'wanted_end', 'joined_at'] as $field) {
        if (isset($entry[$field])) {
            $entry[$field] = qfAt($entry[$field]);
        }
    }
    if (isset($entry['room_code'])) {
        $entry['room_id'] = Room::where('room_code', $entry['room_code'])->value('id');
        unset($entry['room_code']);
    }

    WaitingList::create(array_merge([
        'user_id' => qfStudent('Ben')->id,
        'room_type' => 'discussion',
        'room_id' => null,
        'wanted_start' => qfAt('12:00'),
        'wanted_end' => qfAt('13:00'),
        'party_size' => 1,
        'joined_at' => qfAt('11:00'),
        'status' => 'waiting',
    ], $entry));

    Sanctum::actingAs($aina);

        if ($blocks) {
        qfExtend($booking)->assertStatus(409)
            ->assertJsonPath('message', 'Other students are on the waiting list for this time, so the room goes to them first.');
        expect(qfEndTime($booking))->toBe('12:00');
    } else {
        qfExtendApproved($booking);
        expect(qfEndTime($booking))->toBe('13:00');
    }
})->with([
    'waiting for that hour' => [[], true],
    'holding an offer for that hour' => [['status' => 'offered'], true],
    'wants this exact room' => [['room_code' => 'DISC-01'], true],
    'wants a different room type' => [['room_type' => 'carrel'], false],
    'wants a different room' => [['room_code' => 'DISC-02'], false],
    'wants the hour after' => [['wanted_start' => '13:00', 'wanted_end' => '14:00'], false],
    'already cancelled' => [['status' => 'cancelled'], false],
    'request expired' => [['status' => 'expired'], false],
    'already fulfilled' => [['status' => 'fulfilled'], false],
]);

test('a refused extension hands the room to the queue when the booking ends', function () {
    qfOneRoom();
    $aina = qfStudent('Aina');
    $booking = qfBooking($aina, 'DISC-01', '10:00', '12:00', 'checked_in');
    $ben = qfQueue(qfStudent('Ben'), '11:00', '12:00', '13:00');

    qfClock('11:50');
    Sanctum::actingAs($aina);
    qfExtend($booking)->assertStatus(409)
        ->assertJsonPath('message', 'Other students are on the waiting list for this time, so the room goes to them first.');

    // Aina's time is up: Ben is offered the very room she could not keep.
    qfClock('12:00');
    qfService()->process();

    expect($ben->fresh()->status)->toBe('offered');

    $held = Booking::where('user_id', $ben->user_id)->first();
    expect($held->status)->toBe('held');
    expect($held->room->room_code)->toBe('DISC-01');
    expect($held->start_at->equalTo(qfAt('12:00')))->toBeTrue();
    expect($held->end_at->equalTo(qfAt('13:00')))->toBeTrue();
});

test('an approved extension keeps its room, and the queue is offered the other one', function () {
    qfClock('11:50');
    $aina = qfStudent('Aina');
    $owner = qfStudent('Owner');
    $ben = qfStudent('Ben');

    $ainas = qfBooking($aina, 'DISC-01', '10:00', '12:00', 'checked_in');
    $owners = qfBooking($owner, 'DISC-02', '12:00', '13:00');

    // Nobody is queuing yet, so Aina may extend into 12:00 - 13:00.
    Sanctum::actingAs($aina);
    qfExtendApproved($ainas);
    expect(qfEndTime($ainas))->toBe('13:00');
    // Now both rooms are busy at 12:00, so Ben can join the queue.
    Sanctum::actingAs($ben);
    test()->postJson('/api/waiting-list', [
        'room_type' => 'discussion', 'date' => '2026-11-16', 'start_time' => '12:00', 'duration' => 1,
    ])->assertCreated()->assertJsonPath('entry.status', 'waiting');

    // Owner cancels: Ben is offered Owner's room, never the one Aina extended.
    qfCancel($owners);

    $entry = WaitingList::where('user_id', $ben->id)->first();
    expect($entry->status)->toBe('offered');
    expect(qfOfferedRoom($entry))->toBe('DISC-02');
    expect(qfEndTime($ainas))->toBe('13:00');
    expect(Booking::active()->where('room_id', Room::where('room_code', 'DISC-01')->value('id'))->count())->toBe(1);
});