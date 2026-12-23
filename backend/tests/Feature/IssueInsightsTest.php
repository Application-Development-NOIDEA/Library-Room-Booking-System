<?php

use App\Models\AiReportSummary;
use App\Models\Booking;
use App\Models\IssueReport;
use App\Models\IssueReportAnalysis;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/* KAN-40 frequent issues by room/category, KAN-42 staff dashboard widgets. */

/* Clock: Wednesday 23 Dec 2026, 10:00 in Malaysia (= 02:00 UTC). */
beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 23, 2, 0, 0, 'UTC'));

    Room::insert([
        ['room_code' => 'DISC-01', 'room_name' => 'Discussion Room 1', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'DISC-02', 'room_name' => 'Discussion Room 2', 'room_type' => 'discussion', 'capacity' => 6, 'status' => 'active'],
        ['room_code' => 'CAR-01', 'room_name' => 'Carrel Room 1', 'room_type' => 'carrel', 'capacity' => 1, 'status' => 'active'],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function iiUser(string $role): User
{
    $user = User::create(['name' => ucfirst($role), 'email' => uniqid('ii'.$role).'@utm.my', 'password' => 'Password123']);
    $user->role = $role;
    $user->save();

    return $user;
}

/** A report $daysAgo days ago. $ai = [state, category, severity] for an AI analysis. */
function iiReport(string $roomCode, string $category, int $daysAgo = 1, string $status = 'submitted', ?array $ai = null): IssueReport
{
    $student = iiUser('student');
    $roomId = Room::where('room_code', $roomCode)->value('id');

    $booking = Booking::create([
        'user_id' => $student->id, 'room_id' => $roomId,
        'start_at' => now()->subDays($daysAgo)->subHours(3),
        'end_at' => now()->subDays($daysAgo)->subHours(2),
        'status' => 'checked_out',
    ]);

    $report = new IssueReport([
        'booking_id' => $booking->id, 'user_id' => $student->id, 'room_id' => $roomId,
        'issue_category' => $category, 'description' => "Problem with $category.", 'status' => $status,
    ]);
    $report->created_at = now()->subDays($daysAgo);
    $report->save();

    if ($ai) {
        [$state, $aiCategory, $severity] = $ai;
        IssueReportAnalysis::create([
            'issue_report_id' => $report->id, 'state' => $state,
            'review_reason' => $state === 'needs_review' ? 'low_confidence' : null,
            'ai_category' => $aiCategory, 'ai_severity' => $severity, 'ai_summary' => 'A problem.', 'ai_confidence' => 0.9,
            'final_category' => $state === 'needs_review' ? null : $aiCategory,
            'final_severity' => $state === 'needs_review' ? null : $severity,
            'final_summary' => $state === 'needs_review' ? null : 'A problem.',
        ]);
    }

    return $report;
}

test('only staff can see issue insights', function () {
    test()->getJson('/api/staff/issue-insights')->assertUnauthorized();

    Sanctum::actingAs(iiUser('student'));
    test()->getJson('/api/staff/issue-insights')->assertForbidden();
});

test('reports are counted by room and category, busiest room first', function () {
    iiReport('DISC-01', 'wifi', 1);
    iiReport('DISC-01', 'wifi', 3, 'resolved');
    iiReport('DISC-01', 'lighting', 2);
    iiReport('CAR-01', 'power', 4);
    Sanctum::actingAs(iiUser('staff'));

    $data = test()->getJson('/api/staff/issue-insights')->assertOk()
        ->assertJsonPath('days', 30)
        ->assertJsonPath('total', 4)
        ->json();

    expect($data['rooms'][0])->toMatchArray([
        'room_code' => 'DISC-01', 'total' => 3, 'open' => 2, 'counts' => ['wifi' => 2, 'lighting' => 1],
    ]);
    expect($data['rooms'][1]['room_code'])->toBe('CAR-01');
    expect($data['categories'][0])->toMatchArray(['category' => 'wifi', 'label' => 'Wi-Fi', 'count' => 2, 'open' => 1]);
});

test('the same problem twice in one room is a hotspot, urgent ones first', function () {
    iiReport('DISC-01', 'wifi', 1);
    iiReport('DISC-01', 'wifi', 5);
    iiReport('DISC-02', 'power', 2, 'submitted', ['auto_accepted', 'power', 'high']);
    iiReport('DISC-02', 'power', 6);
    iiReport('CAR-01', 'lighting', 1); // only once: not a hotspot
    Sanctum::actingAs(iiUser('staff'));

    $hotspots = test()->getJson('/api/staff/issue-insights')->assertOk()->json('hotspots');

    expect($hotspots)->toHaveCount(2);
    expect($hotspots[0])->toMatchArray(['room_code' => 'DISC-02', 'category' => 'power', 'count' => 2, 'urgent' => true]);
    expect($hotspots[1])->toMatchArray(['room_code' => 'DISC-01', 'label' => 'Wi-Fi', 'count' => 2, 'urgent' => false, 'last_reported' => '2026-12-22']);
});

test('a trusted AI category is used, an unreviewed one is not', function () {
    // Student said "other", the AI confidently said air conditioning.
    iiReport('DISC-01', 'other', 1, 'submitted', ['auto_accepted', 'air_conditioning', 'medium']);
    // Student said "furniture", the AI was unsure (needs review): keep the student's.
    iiReport('DISC-01', 'furniture', 1, 'submitted', ['needs_review', 'power', 'high']);
    Sanctum::actingAs(iiUser('staff'));

    $counts = test()->getJson('/api/staff/issue-insights')->assertOk()->json('rooms.0.counts');

    expect($counts)->toBe(['air_conditioning' => 1, 'furniture' => 1]);
});

test('the period can be 7, 30 or 90 days', function () {
    iiReport('DISC-01', 'wifi', 2);
    iiReport('DISC-01', 'wifi', 20);
    iiReport('DISC-01', 'wifi', 60);
    Sanctum::actingAs(iiUser('staff'));

    test()->getJson('/api/staff/issue-insights?days=7')->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('from', '2026-12-17')->assertJsonPath('to', '2026-12-23');
    test()->getJson('/api/staff/issue-insights?days=90')->assertOk()->assertJsonPath('total', 3);
    test()->getJson('/api/staff/issue-insights?days=12')->assertStatus(422);
});

test('dashboard widgets count open, new, urgent and unreviewed reports', function () {
    iiReport('DISC-01', 'wifi', 0);                                                   // today
    iiReport('DISC-01', 'power', 3, 'in_progress', ['auto_accepted', 'power', 'high']); // urgent
    iiReport('DISC-02', 'lighting', 10, 'submitted', ['needs_review', 'lighting', 'high']);
    iiReport('CAR-01', 'furniture', 2, 'resolved', ['staff_reviewed', 'furniture', 'high']); // resolved: not urgent
    Sanctum::actingAs(iiUser('staff'));

    test()->getJson('/api/staff/issue-insights')->assertOk()
        ->assertJsonPath('widgets', [
            'open' => 3, 'in_progress' => 1, 'new_today' => 1, 'new_week' => 3, 'needs_review' => 1, 'urgent_open' => 1,
        ]);
});

test('the latest AI summary is included, or null when there is none', function () {
    Sanctum::actingAs(iiUser('staff'));
    test()->getJson('/api/staff/issue-insights')->assertOk()->assertJsonPath('latest_summary', null);

    AiReportSummary::create([
        'period_start' => '2026-12-14', 'period_end' => '2026-12-20',
        'summary_text' => 'Wi-Fi keeps dropping in DISC-01.',
        'issue_counts' => ['source' => 'ai', 'total' => 3, 'open' => 2, 'unreviewed' => 0, 'by_category' => [], 'by_severity' => [], 'by_room' => []],
        'recurring_issues' => [], 'suggested_actions' => ['Check the DISC-01 router.'],
        'generated_at' => now()->subDay(),
    ]);

    test()->getJson('/api/staff/issue-insights')->assertOk()
        ->assertJsonPath('latest_summary.summary', 'Wi-Fi keeps dropping in DISC-01.')
        ->assertJsonPath('latest_summary.source', 'ai')
        ->assertJsonPath('latest_summary.actions.0', 'Check the DISC-01 router.');
});

test('staff dashboard reports carry the category used for frequent issues', function () {
    iiReport('DISC-01', 'other', 1, 'submitted', ['auto_accepted', 'air_conditioning', 'medium']);
    Sanctum::actingAs(iiUser('staff'));

    test()->getJson('/api/staff/dashboard')->assertOk()
        ->assertJsonPath('reports.0.category_key', 'air_conditioning')
        ->assertJsonPath('reports.0.category', 'Other');
});
