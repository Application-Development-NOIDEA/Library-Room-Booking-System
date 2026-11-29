<?php

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

function ftToken(): array
{
    $user = User::create(['name' => 'Aina', 'email' => uniqid('ft').'@graduate.utm.my', 'password' => 'Password123']);
    $user->role = 'student';
    $user->save();

    return [$user, $user->createToken('test')->plainTextToken];
}

function ftMe(string $token)
{
    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', "Bearer {$token}")->getJson('/api/auth/me');
}

test('a token\'s last-used time is saved at most every 5 minutes', function () {
    [, $token] = ftToken();

    Carbon::setTestNow('2026-11-30 10:00:00');
    ftMe($token)->assertOk();
    expect(PersonalAccessToken::first()->last_used_at->toDateTimeString())->toBe('2026-11-30 10:00:00');

    Carbon::setTestNow('2026-11-30 10:03:00'); // 3 minutes later: no write
    ftMe($token)->assertOk();
    expect(PersonalAccessToken::first()->last_used_at->toDateTimeString())->toBe('2026-11-30 10:00:00');

    Carbon::setTestNow('2026-11-30 10:06:00'); // 6 minutes later: saved again
    ftMe($token)->assertOk();
    expect(PersonalAccessToken::first()->last_used_at->toDateTimeString())->toBe('2026-11-30 10:06:00');
});

test('signing out still deletes the token', function () {
    [, $token] = ftToken();

    test()->withHeader('Authorization', "Bearer {$token}")->postJson('/api/auth/logout')->assertOk();
    expect(PersonalAccessToken::count())->toBe(0);

    ftMe($token)->assertUnauthorized();
});