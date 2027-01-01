<?php

use App\Models\Booking;
use App\Models\IssueReport;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/* Photo links follow the address the app is opened on, not APP_URL (which is often missing the port). */

test('the staff photo link uses the address the request came in on', function () {
    config(['app.url' => 'http://localhost']); // a typical wrong APP_URL: no :8000

    Room::insert([['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active']]);
    $student = User::create(['name' => 'Aina', 'email' => 'pl-aina@graduate.utm.my', 'password' => 'Password123']);
    $staff = User::create(['name' => 'Staff', 'email' => 'pl-staff@utm.my', 'password' => 'Password123']);
    $staff->role = 'staff';
    $staff->save();

    $booking = Booking::create([
        'user_id' => $student->id, 'room_id' => Room::value('id'),
        'start_at' => now()->subHours(3), 'end_at' => now()->subHours(2), 'status' => 'checked_out',
    ]);
    IssueReport::create([
        'booking_id' => $booking->id, 'user_id' => $student->id, 'room_id' => $booking->room_id,
        'issue_category' => 'lighting', 'description' => 'The light is flickering.', 'status' => 'submitted',
        'image_path' => 'issue-reports/photo.jpg',
    ]);

    Sanctum::actingAs($staff);

    test()->getJson('http://127.0.0.1:8000/api/staff/dashboard')->assertOk()
        ->assertJsonPath('reports.0.image_url', 'http://127.0.0.1:8000/storage/issue-reports/photo.jpg');
});
