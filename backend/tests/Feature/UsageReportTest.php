<?php

use App\Models\Booking;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/* Clock: Friday 20 Nov 2026, 12:00 in Malaysia. */
beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 20, 12, 0, 0, 'Asia/Kuala_Lumpur'));

    Room::insert([
        ['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'DISC-02', 'room_name' => 'Discussion Room 2', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'CAR-01', 'room_name' => 'Carrel 1', 'room_type' => 'carrel', 'capacity' => 1, 'status' => 'active'],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function urUser(string $role): User
{
    $user = User::create(['name' => ucfirst($role), 'email' => uniqid($role).'@utm.my', 'password' => 'Password123']);
    $user->role = $role;
    $user->save();

    return $user;
}

function urBook(User $user, string $room, string $start, string $end, string $status): Booking
{
    return Booking::create([
        'user_id' => $user->id,
        'room_id' => Room::where('room_code', $room)->value('id'),
        'start_at' => Carbon::parse($start, 'Asia/Kuala_Lumpur')->utc(),
        'end_at' => Carbon::parse($end, 'Asia/Kuala_Lumpur')->utc(),
        'status' => $status,
    ]);
}

function urSample(): void
{
    $aina = urUser('student');
    $ben = urUser('student');
    $staff = urUser('staff');

    urBook($aina, 'DISC-01', '2026-11-16 10:00', '2026-11-16 12:00', 'checked_out'); // Mon, 2 h
    urBook($aina, 'DISC-01', '2026-11-17 10:00', '2026-11-17 11:00', 'no_show');
    urBook($aina, 'DISC-02', '2026-11-16 14:00', '2026-11-16 16:00', 'cancelled');
    urBook($ben, 'CAR-01', '2026-11-18 08:00', '2026-11-18 12:00', 'checked_out');   // Wed, 4 h
    urBook($ben, 'DISC-02', '2026-11-19 10:00', '2026-11-19 12:00', 'confirmed');    // Thu, 2 h
    urBook($ben, 'DISC-01', '2026-11-10 10:00', '2026-11-10 12:00', 'checked_out');  // before the period
    urBook($staff, 'DISC-02', '2026-11-18 08:00', '2026-11-18 22:00', 'held');       // a room closure
}

function urGet(array $query = [])
{
    return test()->getJson('/api/staff/usage?'.http_build_query(array_merge(['from' => '2026-11-16', 'to' => '2026-11-20'], $query)));
}

test('only staff can see usage reports', function () {
    urGet()->assertUnauthorized();

    Sanctum::actingAs(urUser('student'));
    urGet()->assertForbidden();
});

test('totals, rates and occupancy for a period', function () {
    urSample();
    Sanctum::actingAs(urUser('staff'));

    urGet()->assertOk()
        ->assertJsonPath('days', 5)
        ->assertJsonPath('totals.bookings', 5)       // closure and older booking left out
        ->assertJsonPath('totals.used_bookings', 3)
        ->assertJsonPath('totals.hours', 8)
        ->assertJsonPath('totals.no_shows', 1)
        ->assertJsonPath('totals.no_show_rate', 33.3) // 1 of 3 that started
        ->assertJsonPath('totals.cancel_rate', 20)
        ->assertJsonPath('totals.students', 2)
        ->assertJsonPath('totals.occupancy', 3.8);   // 8 h of 3 rooms x 5 days x 14 h
});

test('busiest hours, weekdays and days', function () {
    urSample();
    Sanctum::actingAs(urUser('staff'));

    $data = urGet()->json();

    $hours = collect($data['by_hour'])->pluck('bookings', 'hour');
    expect($hours[8])->toBe(1);
    expect($hours[10])->toBe(3);
    expect($hours[15])->toBe(0); // the cancelled booking does not count

    $weekdays = collect($data['by_weekday'])->pluck('bookings', 'day');
    expect($weekdays['Mon'])->toBe(1);
    expect($weekdays['Wed'])->toBe(1);
    expect($weekdays['Sun'])->toBe(0);

    expect(collect($data['daily'])->pluck('bookings', 'date')->all())
        ->toEqual(['2026-11-16' => 2, '2026-11-17' => 1, '2026-11-18' => 1, '2026-11-19' => 1, '2026-11-20' => 0]);

    expect($data['top_rooms'][0]['room_code'])->toBe('CAR-01');
});

test('filter by room type', function () {
    urSample();
    Sanctum::actingAs(urUser('staff'));

    urGet(['type' => 'carrel'])->assertOk()
        ->assertJsonPath('totals.bookings', 1)
        ->assertJsonPath('totals.hours', 4)
        ->assertJsonCount(1, 'by_type');
});

test('bad periods and types are rejected', function () {
    Sanctum::actingAs(urUser('staff'));

    urGet(['from' => '2026-11-20', 'to' => '2026-11-10'])->assertStatus(422);
    urGet(['from' => '2026-01-01', 'to' => '2026-11-20'])->assertStatus(422)
        ->assertJsonPath('message', 'Choose a period of 92 days or less.');
    urGet(['type' => 'swimming'])->assertStatus(422)->assertJsonPath('message', 'Unknown room type.');
});