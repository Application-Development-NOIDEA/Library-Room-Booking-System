<?php

use App\Mail\NotificationMail;
use App\Models\Booking;
use App\Models\IssueReport;
use App\Models\Room;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/* Students hear back when staff mark their issue report in progress or resolved. */

beforeEach(function () {
    Mail::fake();
    Room::insert([
        ['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
    ]);
});

function rnUser(string $role): User
{
    $user = User::create(['name' => ucfirst($role), 'email' => uniqid('rs'.$role).'@utm.my', 'password' => 'Password123']);
    $user->role = $role;
    $user->save();

    return $user;
}

function rnReport(User $student, string $category = 'wifi', string $status = 'submitted'): IssueReport
{
    $roomId = Room::where('room_code', 'DISC-01')->value('id');
    $booking = Booking::create([
        'user_id' => $student->id, 'room_id' => $roomId,
        'start_at' => now()->subHours(3), 'end_at' => now()->subHours(2), 'status' => 'checked_out',
    ]);

    return IssueReport::create([
        'booking_id' => $booking->id, 'user_id' => $student->id, 'room_id' => $roomId,
        'issue_category' => $category, 'description' => 'The Wi-Fi keeps dropping.', 'status' => $status,
    ]);
}

function rnLatest(User $student): ?UserNotification
{
    return UserNotification::where('user_id', $student->id)->latest('id')->first();
}

test('resolving a report tells the student it is fixed', function () {
    $student = rnUser('student');
    $report = rnReport($student);
    Sanctum::actingAs(rnUser('staff'));

    test()->patchJson("/api/staff/reports/{$report->id}/status", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('report.status', 'resolved')
        ->assertJsonPath('notified', true);

    $n = rnLatest($student);
    expect($n->message_type)->toBe('report_resolved');
    expect($n->message)->toContain('Wi-Fi report for Discussion Room 1')
        ->toContain('RPT-'.str_pad((string) $report->id, 4, '0', STR_PAD_LEFT))
        ->toContain('has been fixed');
    Mail::assertSent(NotificationMail::class);
});

test('in progress tells the student staff are working on it, with the staff note', function () {
    $student = rnUser('student');
    $report = rnReport($student, 'air_conditioning');
    Sanctum::actingAs(rnUser('staff'));

    test()->patchJson("/api/staff/reports/{$report->id}/status", [
        'status' => 'in_progress',
        'note' => '  Technician   booked for <b>Friday</b>. ',
    ])->assertOk()->assertJsonPath('notified', true);

    $n = rnLatest($student);
    expect($n->message_type)->toBe('report_in_progress');
    expect($n->message)->toContain('working on your air conditioning report')
        ->toEndWith('Note from staff: Technician booked for Friday.');
});

test('no message when the status does not change or goes back to submitted', function () {
    $student = rnUser('student');
    $report = rnReport($student, 'wifi', 'in_progress');
    Sanctum::actingAs(rnUser('staff'));

    test()->patchJson("/api/staff/reports/{$report->id}/status", ['status' => 'in_progress'])
        ->assertOk()->assertJsonPath('notified', false);
    test()->patchJson("/api/staff/reports/{$report->id}/status", ['status' => 'submitted'])
        ->assertOk()->assertJsonPath('notified', false);

    expect(UserNotification::where('user_id', $student->id)->count())->toBe(0);
});

test('the note must be short', function () {
    $report = rnReport(rnUser('student'));
    Sanctum::actingAs(rnUser('staff'));

    test()->patchJson("/api/staff/reports/{$report->id}/status", ['status' => 'resolved', 'note' => str_repeat('a', 301)])
        ->assertStatus(422)->assertJsonValidationErrors('note');
    expect($report->fresh()->status)->toBe('submitted');
});

test('students cannot change report status', function () {
    $student = rnUser('student');
    $report = rnReport($student);
    Sanctum::actingAs($student);

    test()->patchJson("/api/staff/reports/{$report->id}/status", ['status' => 'resolved'])->assertForbidden();
});

test('the bell shows a title and a button to the reports page', function () {
    $student = rnUser('student');
    $report = rnReport($student);
    Sanctum::actingAs(rnUser('staff'));
    test()->patchJson("/api/staff/reports/{$report->id}/status", ['status' => 'resolved'])->assertOk();

    Sanctum::actingAs($student);
    test()->getJson('/api/notifications')->assertOk()
        ->assertJsonPath('notifications.0.title', 'Your reported problem is fixed')
        ->assertJsonPath('notifications.0.action.page', 'feedback');
});
