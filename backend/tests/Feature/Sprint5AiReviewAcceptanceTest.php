<?php

use App\Models\Booking;
use App\Models\IssueReport;
use App\Models\IssueReportAnalysis;
use App\Models\Room;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiOutputValidator;
use App\Services\Ai\IssueReportAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Fixed responses; never calls a real AI provider during acceptance tests. */
class K52DeterministicAiClient implements AiClient
{
    public function __construct(private string $answer = '', private bool $fail = false) {}

    public function analyze(IssueReport $report): string
    {
        if ($this->fail) {
            throw new RuntimeException('Simulated AI provider unavailable');
        }

        return $this->answer;
    }
}

function k52User(string $role): User
{
    $user = User::create([
        'name' => 'KAN52 '.ucfirst($role),
        'email' => uniqid('k52'.$role).'@utm.my',
        'password' => 'Password123',
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

function k52Report(): IssueReport
{
    Room::insert([[
        'room_code' => 'K52-DISC-01',
        'room_name' => 'KAN-52 Test Room',
        'room_type' => 'discussion',
        'capacity' => 6,
        'status' => 'active',
    ]]);

    $student = k52User('student');
    $booking = Booking::create([
        'user_id' => $student->id,
        'room_id' => Room::value('id'),
        'start_at' => now()->subDays(2),
        'end_at' => now()->subDays(2)->addHours(2),
        'status' => 'checked_out',
    ]);

    return IssueReport::create([
        'booking_id' => $booking->id,
        'user_id' => $student->id,
        'room_id' => $booking->room_id,
        'issue_category' => 'lighting',
        'description' => 'The ceiling light is repeatedly flickering.',
        'status' => 'submitted',
    ]);
}

function k52Analyze(IssueReport $report, string $reply = '', bool $fail = false): IssueReportAnalysis
{
    return (new IssueReportAnalyzer(
        new K52DeterministicAiClient($reply, $fail),
        new AiOutputValidator(),
    ))->analyze($report);
}

test('KAN-52: confident valid AI response is accepted, without entering staff queue', function () {
    $report = k52Report();

    $analysis = k52Analyze($report, json_encode([
        'category' => 'lighting',
        'severity' => 'medium',
        'summary' => 'Ceiling lights are repeatedly flickering.',
        'confidence' => 0.98,
        'unexpected_debug' => 'ignored',
    ]));

    expect($analysis->state)->toBe('auto_accepted');
    expect($analysis->final_category)->toBe('lighting');
    expect($analysis->final_severity)->toBe('medium');

    Sanctum::actingAs(k52User('staff'));
    test()->getJson('/api/staff/issue-reports/review')
        ->assertOk()
        ->assertJsonPath('pending_count', 0);
});

test('KAN-52: uncertain AI response requires staff review, and a staff decision is saved', function () {
    $report = k52Report();
    $analysis = k52Analyze($report, json_encode([
        'category' => 'wifi',
        'severity' => 'low',
        'summary' => 'A network problem may be affecting this room.',
        'confidence' => 0.20,
    ]));

    expect($analysis->state)->toBe('needs_review');
    expect($analysis->review_reason)->toBe('low_confidence');
    expect($analysis->final_category)->toBeNull();

    $staff = k52User('staff');
    Sanctum::actingAs($staff);
    test()->getJson('/api/staff/issue-reports/review')
        ->assertOk()
        ->assertJsonPath('pending_count', 1)
        ->assertJsonPath('items.0.reason', 'low_confidence')
        ->assertJsonPath('items.0.ai_suggestion.category', 'wifi');

    test()->postJson("/api/staff/issue-reports/{$report->id}/review", [
        'category' => 'lighting',
        'severity' => 'high',
        'summary' => 'Flickering ceiling light needs staff inspection.',
        'note' => 'Corrected after reading the original report.',
    ])->assertOk()->assertJsonPath('review.state', 'staff_reviewed');

    $saved = $analysis->fresh();
    expect($saved->reviewed_by)->toBe($staff->id);
    expect($saved->final_category)->toBe('lighting');
    expect($saved->final_severity)->toBe('high');
    expect($saved->review_note)->toContain('Corrected');
    test()->getJson('/api/staff/issue-reports/review')->assertJsonPath('pending_count', 0);
    test()->postJson("/api/staff/issue-reports/{$report->id}/review", [
        'category' => 'wifi',
        'severity' => 'low',
        'summary' => 'Should not overwrite a completed review.',
    ])->assertStatus(409);
});

test('KAN-52: malformed AI response is never silently accepted', function () {
    $report = k52Report();
    $analysis = k52Analyze($report, '{"category":"unknown","severity":"high","summary":"Light is broken.","confidence":0.95}');

    expect($analysis->state)->toBe('needs_review');
    expect($analysis->review_reason)->toBe('invalid_output');
    expect($analysis->final_category)->toBeNull();

    Sanctum::actingAs(k52User('staff'));
    test()->getJson('/api/staff/issue-reports/review')
        ->assertOk()
        ->assertJsonPath('pending_count', 1)
        ->assertJsonPath('items.0.reason', 'invalid_output');
});

test('KAN-52: AI provider outage falls back to manual staff review without losing report', function () {
    $report = k52Report();
    $analysis = k52Analyze($report, '', true);

    expect($analysis->state)->toBe('needs_review');
    expect($analysis->review_reason)->toBe('ai_error');
    expect($analysis->final_category)->toBeNull();
    expect(IssueReport::find($report->id))->not->toBeNull();

    Sanctum::actingAs(k52User('staff'));
    test()->getJson('/api/staff/issue-reports/review')
        ->assertOk()
        ->assertJsonPath('pending_count', 1)
        ->assertJsonPath('items.0.ai_suggestion', null);
});
