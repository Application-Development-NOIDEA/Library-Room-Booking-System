<?php

use App\Models\Booking;
use App\Models\IssueReport;
use App\Models\Room;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/* Urgent issue: staff close a room and the students booked there are moved to a similar free room. */

beforeEach(function () {
    Mail::fake();
    Carbon::setTestNow(Carbon::create(2027, 1, 4, 1, 0, 0, 'UTC')); // Mon 4 Jan, 9:00 AM Malaysia

    Room::insert([
        ['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'DISC-02', 'room_name' => 'Discussion Room 2', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'DISC-03', 'room_name' => 'Discussion Room 3', 'room_type' => 'discussion', 'capacity' => 8, 'status' => 'active'],
        ['room_code' => 'DISC-04', 'room_name' => 'Discussion Room 4', 'room_type' => 'discussion', 'capacity' => 4, 'status' => 'active'],
        ['room_code' => 'CAR-01', 'room_name' => 'Carrel 1', 'room_type' => 'carrel', 'capacity' => 1, 'status' => 'active'],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function rbRoom(string $code): Room
{
    return Room::where('room_code', $code)->firstOrFail();
}

function rbUser(string $role = 'student'): User
{
    $user = User::create(['name' => ucfirst($role).' '.uniqid(), 'email' => uniqid('rb').'@utm.my', 'password' => 'Password123']);
    $user->role = $role;
    $user->save();

    return $user;
}

/** Booking in $code, $hoursAhead from now, for $hours. */
function rbBook(string $code, int $hoursAhead, int $hours = 2, string $status = 'confirmed', ?User $user = null): Booking
{
    return Booking::create([
        'user_id' => ($user ?? rbUser())->id,
        'room_id' => rbRoom($code)->id,
        'start_at' => now()->addHours($hoursAhead),
        'end_at' => now()->addHours($hoursAhead + $hours),
        'status' => $status,
    ]);
}

test('only staff can use it', function () {
    $room = rbRoom('DISC-01');
    test()->getJson("/api/staff/rooms/{$room->id}/rebook-preview")->assertUnauthorized();

    Sanctum::actingAs(rbUser());
    test()->getJson("/api/staff/rooms/{$room->id}/rebook-preview")->assertForbidden();
    test()->postJson("/api/staff/rooms/{$room->id}/close-and-rebook")->assertForbidden();
});

test('preview shows where each booking would go, without changing anything', function () {
    $a = rbBook('DISC-01', 1);
    rbBook('DISC-02', 1); // DISC-02 busy at the same time
    Sanctum::actingAs(rbUser('staff'));

    $room = rbRoom('DISC-01');
    test()->getJson("/api/staff/rooms/{$room->id}/rebook-preview")->assertOk()
        ->assertJsonPath('moves.0.reference', $a->reference)
        ->assertJsonPath('moves.0.to.code', 'DISC-03') // DISC-04 is too small, DISC-02 is busy
        ->assertJsonPath('summary', ['move' => 1, 'cancel' => 0, 'in_room' => 0]);

    expect($a->fresh()->room_id)->toBe($room->id);
    expect($room->fresh()->status)->toBe('active');
});

test('closing moves bookings to a similar free room and tells the student', function () {
    $student = rbUser();
    $booking = rbBook('DISC-01', 3, 2, 'confirmed', $student);
    $room = rbRoom('DISC-01');
    $report = IssueReport::create([
        'booking_id' => rbBook('DISC-01', -5, 1, 'checked_out')->id, 'user_id' => rbUser()->id, 'room_id' => $room->id,
        'issue_category' => 'power', 'description' => 'No power at all.', 'status' => 'submitted',
    ]);
    Sanctum::actingAs(rbUser('staff'));

    test()->postJson("/api/staff/rooms/{$room->id}/close-and-rebook", ['report_id' => $report->id, 'note' => 'Electrician coming.'])
        ->assertOk()
        ->assertJsonPath('moved', 1)
        ->assertJsonPath('cancelled', 0);

    expect($room->fresh()->status)->toBe('maintenance');
    expect($booking->fresh()->room_id)->toBe(rbRoom('DISC-02')->id);
    expect($booking->fresh()->status)->toBe('confirmed');

    $n = UserNotification::where('user_id', $student->id)->latest('id')->first();
    expect($n->message_type)->toBe('booking_changed_by_staff');
    expect($n->message)->toContain('Discussion Room 1 has an urgent problem (power)')
        ->toContain('moved your booking')
        ->toContain('to Discussion Room 2')
        ->toContain('QR code still works')
        ->toEndWith('Note from staff: Electrician coming.');
});

test('two bookings at the same time are not moved into the same room', function () {
    $a = rbBook('DISC-01', 1);
    $b = rbBook('DISC-01', 1); // two bookings, same slot (old data)
    Sanctum::actingAs(rbUser('staff'));

    test()->postJson('/api/staff/rooms/'.rbRoom('DISC-01')->id.'/close-and-rebook')->assertOk()->assertJsonPath('moved', 2);

    expect([$a->fresh()->room_id, $b->fresh()->room_id])
        ->toEqualCanonicalizing([rbRoom('DISC-02')->id, rbRoom('DISC-03')->id]);
});

test('with no similar room free, the booking is cancelled and the student is told', function () {
    $student = rbUser();
    $booking = rbBook('CAR-01', 2, 2, 'confirmed', $student); // the only carrel
    Sanctum::actingAs(rbUser('staff'));

    test()->postJson('/api/staff/rooms/'.rbRoom('CAR-01')->id.'/close-and-rebook')->assertOk()
        ->assertJsonPath('moved', 0)
        ->assertJsonPath('cancelled', 1);

    expect($booking->fresh()->status)->toBe('cancelled');
    $n = UserNotification::where('user_id', $student->id)->latest('id')->first();
    expect($n->message_type)->toBe('booking_cancelled_by_staff');
    expect($n->message)->toContain('was cancelled')->toContain('waiting list');
});

test('rooms under maintenance are skipped', function () {
    rbRoom('DISC-02')->update(['status' => 'maintenance']);
    $booking = rbBook('DISC-01', 1);
    Sanctum::actingAs(rbUser('staff'));

    test()->postJson('/api/staff/rooms/'.rbRoom('DISC-01')->id.'/close-and-rebook')->assertOk();

    expect($booking->fresh()->room_id)->toBe(rbRoom('DISC-03')->id);
});

test('a room with open problem reports is picked last', function () {
    // DISC-02 would normally win (closest size) but it has an open report
    IssueReport::create([
        'booking_id' => rbBook('DISC-02', -5, 1, 'checked_out')->id, 'user_id' => rbUser()->id, 'room_id' => rbRoom('DISC-02')->id,
        'issue_category' => 'lighting', 'description' => 'A light is flickering.', 'status' => 'submitted',
    ]);
    $booking = rbBook('DISC-01', 1);
    Sanctum::actingAs(rbUser('staff'));

    test()->postJson('/api/staff/rooms/'.rbRoom('DISC-01')->id.'/close-and-rebook')->assertOk();

    expect($booking->fresh()->room_id)->toBe(rbRoom('DISC-03')->id);
});

test('students already in the room, past bookings and staff closures are left alone', function () {
    $inside = rbBook('DISC-01', -1, 2, 'checked_in');
    $past = rbBook('DISC-01', -5, 1, 'checked_out');
    $closure = rbBook('DISC-01', 6, 1, 'held', rbUser('staff'));
    Sanctum::actingAs(rbUser('staff'));

    test()->postJson('/api/staff/rooms/'.rbRoom('DISC-01')->id.'/close-and-rebook')->assertOk()
        ->assertJsonPath('moved', 0)
        ->assertJsonPath('in_room', 1)
        ->assertJsonPath('message', fn ($m) => str_contains($m, '1 student is in the room now'));

    expect($inside->fresh()->room_id)->toBe(rbRoom('DISC-01')->id);
    expect($past->fresh()->room_id)->toBe(rbRoom('DISC-01')->id);
    expect($closure->fresh()->room_id)->toBe(rbRoom('DISC-01')->id);
});
