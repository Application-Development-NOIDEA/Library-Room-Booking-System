<?php

use App\Models\Booking;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** KAN-43: isolate role-access and ownership regression checks. */
function k43User(string $role): User
{
    $user = User::create([
        'name' => 'KAN43 '.ucfirst($role),
        'email' => uniqid('k43'.$role).'@utm.my',
        'password' => 'Password123',
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

function k43Booking(User $owner): Booking
{
    if (! Room::exists()) {
        Room::insert([[
            'room_code' => 'K43-DISC-01',
            'room_name' => 'KAN-43 Test Room',
            'room_type' => 'discussion',
            'capacity' => 6,
            'status' => 'active',
        ]]);
    }

    return Booking::create([
        'user_id' => $owner->id,
        'room_id' => Room::value('id'),
        'start_at' => now()->addHours(2),
        'end_at' => now()->addHours(4),
        'status' => 'confirmed',
    ]);
}

test('KAN-43: unauthenticated visitors cannot access private booking or staff resources', function () {
    test()->getJson('/api/bookings/mine')->assertUnauthorized();
    test()->getJson('/api/reports/mine')->assertUnauthorized();
    test()->getJson('/api/staff/dashboard')->assertUnauthorized();
    test()->getJson('/api/staff/issue-reports/review')->assertUnauthorized();
    test()->getJson('/api/staff/issue-insights')->assertUnauthorized();
    test()->getJson('/api/staff/report-summaries')->assertUnauthorized();
});

test('KAN-43: student tokens cannot call any sensitive staff review or operational routes', function () {
    Sanctum::actingAs(k43User('student'));

    test()->getJson('/api/staff/dashboard')->assertForbidden();
    test()->getJson('/api/staff/bookings')->assertForbidden();
    test()->getJson('/api/staff/issue-reports/review')->assertForbidden();
    test()->getJson('/api/staff/issue-insights')->assertForbidden();
    test()->getJson('/api/staff/report-summaries')->assertForbidden();
    test()->postJson('/api/staff/bookings/lookup', ['reference' => 'BK-0001'])->assertForbidden();
    test()->postJson('/api/staff/issue-reports/123/review', [
        'category' => 'lighting',
        'severity' => 'high',
        'summary' => 'The lights are not working.',
    ])->assertForbidden();
    test()->postJson('/api/staff/report-summaries', [
        'from' => now()->toDateString(),
        'to' => now()->toDateString(),
    ])->assertForbidden();
});

test('KAN-43: staff tokens cannot impersonate students at student-only endpoints', function () {
    Sanctum::actingAs(k43User('staff'));
    test()->getJson('/api/bookings/mine')->assertForbidden();
    test()->getJson('/api/reports/mine')->assertForbidden();
    test()->getJson('/api/waiting-list/mine')->assertForbidden();
    test()->postJson('/api/reports/suggest', [
        'description' => 'The ceiling light keeps flickering.',
    ])->assertForbidden();
});

test('KAN-43: student cannot access or alter another students booking by guessing the ID', function () {
    $owner = k43User('student');
    $booking = k43Booking($owner);

    Sanctum::actingAs(k43User('student'));

    test()->getJson('/api/bookings/mine')
        ->assertOk()
        ->assertJsonCount(0, 'bookings');
    test()->postJson("/api/bookings/{$booking->id}/cancel")->assertForbidden();
    test()->postJson("/api/bookings/{$booking->id}/extend", ['hours' => 1])->assertForbidden();
    test()->postJson("/api/bookings/{$booking->id}/qr")->assertNotFound();
    test()->getJson("/api/bookings/{$booking->id}/qr/status")->assertNotFound();

    expect($booking->fresh()->status)->toBe('confirmed');
    expect($booking->fresh()->qr_token_hash)->toBeNull();

    Sanctum::actingAs($owner);
    test()->getJson('/api/bookings/mine')
        ->assertOk()
        ->assertJsonCount(1, 'bookings')
        ->assertJsonPath('bookings.0.id', $booking->id);
    test()->getJson("/api/bookings/{$booking->id}/qr/status")->assertOk();
});

test('KAN-43: staff operations work but never reveal the configured AI key', function () {
    $key = 'KAN43_FAKE_KEY_DO_NOT_LEAK';
    config(['services.gemini.key' => $key]);

    Sanctum::actingAs(k43User('staff'));
    foreach ([
        '/api/staff/dashboard',
        '/api/staff/issue-reports/review',
        '/api/staff/report-summaries',
    ] as $path) {
        $response = test()->getJson($path)->assertOk();
        expect($response->getContent())->not->toContain($key);
    }
});
