<?php

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('chat requires authentication', function () {
    $this->postJson('/api/chat', ['message' => 'Where is DISC-01?'])->assertUnauthorized();
    $this->postJson('/api/staff/chat', ['message' => 'Latest audit log'])->assertUnauthorized();
});

test('a student cannot read audit logs or switch to the staff chat endpoint', function () {
    $student = User::factory()->create(['role' => 'student']);
    AuditLog::create(['action' => 'private_audit_event', 'created_at' => now()]);
    Sanctum::actingAs($student);

    $response = $this->postJson('/api/chat', ['message' => 'Latest audit log', 'role' => 'staff']);
    $response->assertForbidden();
    expect($response->getContent())->not->toContain('private_audit_event');

    $this->postJson('/api/staff/chat', ['message' => 'Latest audit log'])->assertForbidden();
});

test('staff receive newest recorded audit entries without raw sensitive details', function () {
    $staff = User::factory()->create(['role' => 'staff', 'name' => 'Library Staff']);
    AuditLog::create(['action' => 'login', 'created_at' => '2026-12-30 02:00:00']);
    AuditLog::create([
        'actor_id' => $staff->id,
        'actor_role' => 'staff',
        'action' => 'room_status_changed',
        'subject_type' => 'Room',
        'subject_id' => 15,
        'details' => ['private' => 'never-expose-this'],
        'ip_address' => '192.0.2.1',
        'created_at' => '2026-12-30 03:00:00',
    ]);
    Sanctum::actingAs($staff);

    $response = $this->postJson('/api/staff/chat', ['message' => 'What is the latest audit log?'])
        ->assertOk()->assertJsonPath('source', 'Live · Audit logs · Staff only');

    $reply = $response->json('reply');
    expect($reply)->toContain('Room Status Changed', 'Library Staff', 'Room #15')
        ->not->toContain('Login', 'never-expose-this', '192.0.2.1');
});

test('staff get an honest response when there are no audit records', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'staff']));

    $this->postJson('/api/staff/chat', ['message' => 'Show latest 5 audit logs'])
        ->assertOk()->assertJsonPath('reply', 'No matching audit records have been recorded yet.');
});

test('student room searches resolve exact codes and use the stored location', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'student']));
    Room::create(['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'location' => 'Level 2', 'status' => 'active']);
    Room::create(['room_code' => 'DISC-10', 'room_name' => 'Discussion Room 10', 'room_type' => 'discussion', 'capacity' => 6, 'location' => 'Level 4', 'status' => 'active']);

    $response = $this->postJson('/api/chat', ['message' => 'Where is DISC-01?'])->assertOk();

    expect($response->json('reply'))->toContain('Discussion Room 1 (DISC-01)', 'Level 2')->not->toContain('DISC-10', 'Level 4');
});

test('room search does not fabricate an unrecorded location', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'student']));
    Room::create(['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']);

    $response = $this->postJson('/api/chat', ['message' => 'Where is Discussion Room 1?'])->assertOk();

    expect($response->json('reply'))->toContain('Location not recorded');
});

test('unknown room searches return a clarification instead of another room', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'student']));
    Room::create(['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']);

    $response = $this->postJson('/api/chat', ['message' => 'Where is Discussion Room 99?'])->assertOk();

    expect($response->json('reply'))->toContain('could not find that room');
});

test('student booking responses contain only the authenticated student booking', function () {
    $student = User::factory()->create();
    $other = User::factory()->create();
    $room = Room::create(['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']);
    $now = now();
    $otherBooking = Booking::create(['user_id' => $other->id, 'room_id' => $room->id, 'start_at' => $now->copy()->addHour(), 'end_at' => $now->copy()->addHours(2), 'status' => 'confirmed']);
    $ownBooking = Booking::create(['user_id' => $student->id, 'room_id' => $room->id, 'start_at' => $now->copy()->addHours(3), 'end_at' => $now->copy()->addHours(4), 'status' => 'confirmed']);
    Sanctum::actingAs($student);

    $response = $this->postJson('/api/chat', ['message' => 'What is my next booking?', 'user_id' => $other->id])->assertOk();

    expect($response->json('reply'))->toContain($ownBooking->reference)->not->toContain($otherBooking->reference);
});

test('current room availability excludes occupied and closed rooms', function () {
    $student = User::factory()->create();
    Sanctum::actingAs($student);
    $free = Room::create(['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']);
    $occupied = Room::create(['room_code' => 'DISC-02', 'room_name' => 'Discussion Room 2', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']);
    Room::create(['room_code' => 'DISC-03', 'room_name' => 'Discussion Room 3', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'maintenance']);
    Booking::create(['user_id' => $student->id, 'room_id' => $occupied->id, 'start_at' => now()->subHour(), 'end_at' => now()->addHour(), 'status' => 'confirmed']);

    $response = $this->postJson('/api/chat', ['message' => 'Which rooms are available now?'])->assertOk();

    expect($response->json('reply'))->toContain('1 of 2 matching rooms', $free->room_code)->not->toContain('DISC-02', 'DISC-03');
});

test('chat validates the question', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/chat', [])->assertUnprocessable()->assertJsonValidationErrors('message');
    $this->postJson('/api/chat', ['message' => str_repeat('a', 501)])->assertUnprocessable()->assertJsonValidationErrors('message');
});

test('a real staff room status change appears in the audit assistant', function () {
    $staff = User::factory()->create(['role' => 'staff', 'name' => 'Library Staff']);
    $room = Room::create(['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']);
    Sanctum::actingAs($staff);

    $this->patchJson("/api/staff/rooms/{$room->id}/status", ['status' => 'maintenance'])->assertOk();
    $response = $this->postJson('/api/staff/chat', ['message' => 'What is the latest audit log?'])->assertOk();

    expect($response->json('reply'))->toContain('Room Status Changed', "Room #{$room->id}", 'Library Staff');
});
