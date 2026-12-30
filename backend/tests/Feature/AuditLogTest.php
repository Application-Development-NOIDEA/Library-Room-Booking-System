<?php

use App\Models\AuditLog;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function alUser(string $email, string $role = 'student'): User
{
    $user = User::create(['name' => ucfirst($role), 'email' => $email, 'password' => 'Password123']);
    $user->role = $role;
    $user->save();

    return $user;
}

test('five wrong passwords lock that account, even for the right password, and everything is logged', function () {
    alUser('lock@graduate.utm.my');

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/auth/login', ['email' => 'lock@graduate.utm.my', 'password' => 'wrong'])->assertStatus(401);
    }

    $this->postJson('/api/auth/login', ['email' => 'lock@graduate.utm.my', 'password' => 'Password123'])
        ->assertStatus(429);

    expect(AuditLog::where('action', 'login_failed')->count())->toBe(5);
    expect(AuditLog::where('action', 'login_locked')->count())->toBe(1);
});

test('a lockout on one account does not block another account', function () {
    alUser('a@graduate.utm.my');
    alUser('b@graduate.utm.my');

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/auth/login', ['email' => 'a@graduate.utm.my', 'password' => 'wrong'])->assertStatus(401);
    }

    $this->postJson('/api/auth/login', ['email' => 'b@graduate.utm.my', 'password' => 'Password123'])->assertOk();
});

test('a good login clears earlier mistakes and is logged without the password', function () {
    $user = alUser('ok@graduate.utm.my');

    foreach (range(1, 4) as $i) {
        $this->postJson('/api/auth/login', ['email' => 'ok@graduate.utm.my', 'password' => 'wrong'])->assertStatus(401);
    }
    $this->postJson('/api/auth/login', ['email' => 'ok@graduate.utm.my', 'password' => 'Password123'])->assertOk();

    // The counter was reset, so four more mistakes still do not lock the account.
    foreach (range(1, 4) as $i) {
        $this->postJson('/api/auth/login', ['email' => 'ok@graduate.utm.my', 'password' => 'wrong'])->assertStatus(401);
    }

    $log = AuditLog::where('action', 'login')->first();
    expect($log->actor_id)->toBe($user->id);
    expect(json_encode(AuditLog::all()->toArray()))->not->toContain('Password123');
});

test('a staff member changing a room status is recorded with who and what', function () {
    Room::insert([['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']]);
    $room = Room::first();
    $staff = alUser('staff@utm.my', 'staff');

    Sanctum::actingAs($staff);
    $this->patchJson("/api/staff/rooms/{$room->id}/status", ['status' => 'maintenance'])->assertOk();

    $log = AuditLog::where('action', 'room_status_changed')->first();
    expect($log->actor_id)->toBe($staff->id);
    expect($log->actor_role)->toBe('staff');
    expect($log->subject_type)->toBe('Room');
    expect($log->subject_id)->toBe($room->id);
    expect($log->details)->toBe(['from' => 'active', 'to' => 'maintenance']);
});