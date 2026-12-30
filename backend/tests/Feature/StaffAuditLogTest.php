<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('the audit dashboard rejects unauthenticated requests with 401', function () {
    $this->getJson('/api/staff/audit-logs')->assertUnauthorized();
});

test('the audit dashboard rejects student requests with 403 even if staff role is supplied', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'student']));

    $this->getJson('/api/staff/audit-logs?role=staff')->assertForbidden();
});

test('staff can browse all recorded logs in pages of ten without exposing raw metadata', function () {
    $staff = User::factory()->create(['role' => 'staff', 'name' => 'Desk Staff']);
    Sanctum::actingAs($staff);
    $latest = null;
    foreach (range(1, 12) as $minute) {
        $latest = AuditLog::create([
            'actor_id' => $staff->id,
            'actor_role' => 'staff',
            'action' => 'room_status_changed',
            'subject_type' => 'Room',
            'subject_id' => 15,
            'created_at' => Carbon::parse('2026-12-30 00:00:00', 'UTC')->addMinutes($minute),
            'details' => ['from' => 'active', 'to' => 'maintenance', 'private' => 'never-expose'],
            'ip_address' => '192.0.2.1',
        ]);
    }

    $first = $this->getJson('/api/staff/audit-logs?page=1')->assertOk()
        ->assertJsonCount(10, 'records')->assertJsonPath('total', 12)->assertJsonPath('last_page', 2)
        ->assertJsonPath('records.0.id', $latest->id)->assertJsonPath('records.0.change', 'Active → Maintenance');
    expect($first->getContent())->not->toContain('never-expose', '192.0.2.1');

    $this->getJson('/api/staff/audit-logs?page=2')->assertOk()
        ->assertJsonCount(2, 'records')->assertJsonPath('first_item', 11)->assertJsonPath('last_item', 12);
});

test('staff can combine Malaysia date, action and actor filters', function () {
    $staff = User::factory()->create(['role' => 'staff', 'name' => 'Library Staff']);
    $other = User::factory()->create(['role' => 'staff', 'name' => 'Different Actor']);
    Sanctum::actingAs($staff);
    $wanted = AuditLog::create(['actor_id' => $staff->id, 'action' => 'login_failed', 'created_at' => '2026-12-29 16:00:00']);
    AuditLog::create(['actor_id' => $staff->id, 'action' => 'login_failed', 'created_at' => '2026-12-29 15:59:00']);
    AuditLog::create(['actor_id' => $staff->id, 'action' => 'login', 'created_at' => '2026-12-29 17:00:00']);
    AuditLog::create(['actor_id' => $other->id, 'action' => 'login_failed', 'created_at' => '2026-12-29 17:00:00']);

    $this->getJson('/api/staff/audit-logs?from=2026-12-30&to=2026-12-30&action=login_failed&search=Library%20Staff')
        ->assertOk()->assertJsonCount(1, 'records')->assertJsonPath('records.0.id', $wanted->id);
});

test('staff audit date range validation rejects inverted dates with 422', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'staff']));

    $this->getJson('/api/staff/audit-logs?from=2026-12-30&to=2026-12-29')
        ->assertUnprocessable()->assertJsonValidationErrors('to');
});

test('staff asking for all audit logs receives a count and a dashboard link', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'staff']));
    foreach (range(1, 12) as $number) {
        AuditLog::create(['action' => 'login', 'created_at' => now()->subMinutes($number)]);
    }

    $response = $this->postJson('/api/staff/chat', ['message' => 'Show all audit logs'])
        ->assertOk()->assertJsonPath('action.type', 'open_audit_logs');

    expect($response->json('reply'))->toContain('12 matching audit records', '10 per page');
});

test('staff can count failed logins today and open the matching filter', function () {
    $this->travelTo(Carbon::parse('2026-12-30 08:00:00', 'UTC'));
    Sanctum::actingAs(User::factory()->create(['role' => 'staff']));
    AuditLog::create(['action' => 'login_failed', 'created_at' => '2026-12-30 00:00:00']);
    AuditLog::create(['action' => 'login_failed', 'created_at' => '2026-12-29 15:59:00']);
    AuditLog::create(['action' => 'login', 'created_at' => '2026-12-30 01:00:00']);

    $this->postJson('/api/staff/chat', ['message' => 'How many failed logins today?'])
        ->assertOk()->assertJsonPath('reply', 'Login Failed (today): 1.')
        ->assertJsonPath('action.filters.action', 'login_failed')->assertJsonPath('action.filters.from', '2026-12-30');
});

test('the assistant summarizes actual recorded activities rather than generating them', function () {
    $this->travelTo(Carbon::parse('2026-12-30 08:00:00', 'UTC'));
    Sanctum::actingAs(User::factory()->create(['role' => 'staff']));
    AuditLog::create(['action' => 'login', 'created_at' => '2026-12-30 00:00:00']);
    AuditLog::create(['action' => 'check_in', 'created_at' => '2026-12-30 00:10:00']);
    AuditLog::create(['action' => 'login_failed', 'created_at' => '2026-12-29 15:59:00']);

    $response = $this->postJson('/api/staff/chat', ['message' => "Summarize today's activities"])->assertOk();

    expect($response->json('reply'))->toContain('Total recorded events: 2', 'Login: 1', 'Check In: 1')->not->toContain('Login Failed');
});

test('students cannot ask for filtered audit statistics using the student chatbot', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'student']));

    $this->postJson('/api/chat', ['message' => 'How many failed logins today?'])->assertForbidden();
});
