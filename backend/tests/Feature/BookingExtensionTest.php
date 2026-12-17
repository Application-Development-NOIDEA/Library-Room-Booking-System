<?php

use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\Room;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WaitingList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/*
 | Clock: Monday 16 Nov 2026, 11:50 in Malaysia (= 03:50 UTC),
 | so a booking ending at 12:00 is in its last 15 minutes.
 */
beforeEach(function () {
    extAt('11:50');

    Room::insert([
        ['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'DISC-02', 'room_name' => 'Discussion Room 2', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

/** Set the clock to a Malaysian time on 16 Nov 2026. */
function extAt(string $time): void
{
    Carbon::setTestNow(Carbon::parse("2026-11-16 $time", 'Asia/Kuala_Lumpur')->utc());
}

function extStudent(string $name): User
{
    $user = User::create(['name' => $name, 'email' => strtolower($name).'@graduate.utm.my', 'password' => 'Password123']);
    $user->role = 'student';
    $user->save();

    return $user;
}

/** A booking at Malaysian times, in Discussion Room 1 unless another code is given. */
function extBooking(User $user, string $start, string $end, string $status = 'confirmed', string $room = 'DISC-01'): Booking
{
    return Booking::create([
        'user_id' => $user->id,
        'room_id' => Room::where('room_code', $room)->value('id'),
        'start_at' => Carbon::parse("2026-11-16 $start", 'Asia/Kuala_Lumpur')->utc(),
        'end_at' => Carbon::parse("2026-11-16 $end", 'Asia/Kuala_Lumpur')->utc(),
        'status' => $status,
    ]);
}

function extRequest(Booking $booking, int $hours = 1)
{
    return test()->postJson("/api/bookings/{$booking->id}/extend", ['hours' => $hours]);
}

function extStaff(): User
{
    $user = User::create(['name' => 'Staff', 'email' => uniqid('staff').'@utm.my', 'password' => 'Password123']);
    $user->role = 'staff';
    $user->save();

    return $user;
}

function extDecide(BookingExtension $extension, string $decision, ?string $reason = null)
{
    Sanctum::actingAs(extStaff());

    return test()->patchJson("/api/staff/extensions/{$extension->id}/decision", array_filter(['decision' => $decision, 'reason' => $reason]));
}

function extEnd(Booking $booking): string
{
    return $booking->fresh()->end_at->copy()->setTimezone('Asia/Kuala_Lumpur')->format('H:i');
}

function extQueue(string $from, string $to): void
{
    WaitingList::create([
        'user_id' => extStudent('Ben'.uniqid())->id,
        'room_type' => 'discussion',
        'wanted_start' => Carbon::parse("2026-11-16 $from", 'Asia/Kuala_Lumpur')->utc(),
        'wanted_end' => Carbon::parse("2026-11-16 $to", 'Asia/Kuala_Lumpur')->utc(),
        'party_size' => 1,
        'joined_at' => now(),
        'status' => 'waiting',
    ]);
}

test('guests cannot request an extension', function () {
    $booking = extBooking(extStudent('Aina'), '10:00', '12:00');
    extRequest($booking)->assertUnauthorized();
});

test('a request for a free room waits for staff, and staff approval extends it', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00', 'checked_in');
    Sanctum::actingAs($aina);

    extRequest($booking, 2)->assertStatus(202)
        ->assertJsonPath('extension.status', 'pending')
        ->assertJsonPath('extension.requested_end_time', '14:00')
        ->assertJsonPath('booking.end_time', '12:00')          // not extended yet
        ->assertJsonPath('booking.extension_pending', true);
    expect(extEnd($booking))->toBe('12:00');

    $extension = BookingExtension::sole();
    extDecide($extension, 'approved')->assertOk()
        ->assertJsonPath('message', 'Extension approved. The student has been notified.');

    expect(extEnd($booking))->toBe('14:00');
    expect($extension->fresh()->status)->toBe('approved');

    $note = UserNotification::where('user_id', $aina->id)->sole();
    expect($note->message_type)->toBe('extension_approved');
    expect($note->message)->toBe('Your extension for Discussion Room 1 was approved. Your booking now ends at 2:00 PM.');
});

test('staff can reject with a reason, and the booking keeps its time', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00');
    Sanctum::actingAs($aina);
    extRequest($booking)->assertStatus(202);

    extDecide(BookingExtension::sole(), 'rejected', 'Room is needed for a library event.')->assertOk();

    expect(extEnd($booking))->toBe('12:00');
    expect(UserNotification::where('user_id', $aina->id)->sole()->message)
        ->toBe('Your extension request for Discussion Room 1 was not approved. Please finish by 12:00 PM. Reason: Room is needed for a library event.');
});

test('it is refused straight away when someone has booked the next slot', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00');
    extBooking(extStudent('Ben'), '12:00', '13:00');
    Sanctum::actingAs($aina);

    extRequest($booking)->assertStatus(409)
        ->assertJsonPath('extension.status', 'rejected')
        ->assertJsonPath('message', "Someone has booked Discussion Room 1 from 12:00 PM, so it can't be extended.");

    expect(extEnd($booking))->toBe('12:00');
    expect(BookingExtension::where('status', 'pending')->count())->toBe(0);
});

test('students on the waiting list for that time come first', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00');
    extQueue('12:00', '13:00');
    Sanctum::actingAs($aina);

    extRequest($booking)->assertStatus(409)
        ->assertJsonPath('message', 'Other students are on the waiting list for this time, so the room goes to them first.');
});

test('staff approval checks priority again: a student who joined the queue meanwhile comes first', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00');
    Sanctum::actingAs($aina);
    extRequest($booking)->assertStatus(202);

    extQueue('12:00', '13:00'); // joins after the request

    extDecide(BookingExtension::sole(), 'approved')->assertStatus(422)
        ->assertJsonPath('message', 'Cannot approve: other students are on the waiting list for this time, so the room goes to them first.');

    expect(extEnd($booking))->toBe('12:00');
    expect(BookingExtension::sole()->status)->toBe('pending');
});

test('a request that waited too long cannot be approved', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00', 'checked_in');
    Sanctum::actingAs($aina);
    extRequest($booking)->assertStatus(202); // asks for 12:00 - 1:00 PM

    extAt('13:05');
    extDecide(BookingExtension::sole(), 'approved')->assertStatus(422);
    extDecide(BookingExtension::sole(), 'rejected')->assertOk();
});

test('one request at a time, and students cannot decide requests', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00');
    Sanctum::actingAs($aina);

    extRequest($booking)->assertStatus(202);
    extRequest($booking)->assertStatus(409)
        ->assertJsonPath('message', 'You have already asked for more time. The library staff will reply soon.');

    test()->patchJson('/api/staff/extensions/'.BookingExtension::sole()->id.'/decision', ['decision' => 'approved'])->assertForbidden();
});

test('you can only ask in the last 15 minutes of the booking', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00');
    Sanctum::actingAs($aina);

    extAt('11:30');
    extRequest($booking)->assertStatus(422)
        ->assertJsonPath('message', 'You can request an extension in the last 15 minutes of your booking (from 11:45 AM).');

    extAt('11:45');
    extRequest($booking)->assertStatus(202)->assertJsonPath('extension.requested_end_time', '13:00');
});

test('a booking cannot go past closing time', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '20:00', '22:00');
    Sanctum::actingAs($aina);
    extAt('21:50');

    extRequest($booking)->assertStatus(422)
        ->assertJsonPath('message', 'The library closes at 10:00 PM, so this booking can only be extended until then.');
    extRequest($booking, 3)->assertStatus(422)->assertJsonPath('message', 'You can extend by 1 or 2 hours.');
});

test('only your own active bookings can be extended', function () {
    $aina = extStudent('Aina');
    $bens = extBooking(extStudent('Ben'), '10:00', '12:00', 'confirmed', 'DISC-02');
    $cancelled = extBooking($aina, '13:00', '14:00', 'cancelled');
    $ended = extBooking($aina, '08:00', '10:00', 'confirmed');
    Sanctum::actingAs($aina);

    extRequest($bens)->assertForbidden();
    extRequest($cancelled)->assertStatus(422)->assertJsonPath('message', 'Only confirmed or checked-in bookings can be extended.');
    extRequest($ended)->assertStatus(422)->assertJsonPath('message', 'This booking has already ended.');
});

test('the staff dashboard lists pending requests first, with the extra hours', function () {
    $aina = extStudent('Aina');
    $booking = extBooking($aina, '10:00', '12:00');
    Sanctum::actingAs($aina);
    extRequest($booking, 2)->assertStatus(202);

    Sanctum::actingAs(extStaff());
    test()->getJson('/api/staff/dashboard')->assertOk()
        ->assertJsonPath('extensions.0.status', 'pending')
        ->assertJsonPath('extensions.0.extra_hours', 2)
        ->assertJsonPath('extensions.0.current_end', '12:00')
        ->assertJsonPath('extensions.0.requested_end', '14:00')
        ->assertJsonPath('extensions.0.too_late', false);
});

test('my bookings says which bookings can be extended, and from when', function () {
    $aina = extStudent('Aina');
    extBooking($aina, '10:00', '12:00');                        // in its last 15 minutes
    extBooking($aina, '13:00', '14:00', 'confirmed', 'DISC-02'); // later today
    extBooking($aina, '20:00', '22:00');                        // ends at closing time
    Sanctum::actingAs($aina);

    $bookings = collect(test()->getJson('/api/bookings/mine')->assertOk()->json('bookings'))->keyBy('end_time');

    expect($bookings['12:00']['can_extend'])->toBeTrue();
    expect($bookings['14:00']['can_extend'])->toBeFalse();
    expect($bookings['14:00']['extend_from'])->toBe('13:45');
    expect($bookings['22:00']['can_extend'])->toBeFalse();
    expect($bookings['22:00']['extend_from'])->toBeNull();
});