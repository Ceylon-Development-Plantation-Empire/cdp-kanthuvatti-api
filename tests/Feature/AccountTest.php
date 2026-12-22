<?php

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->user = actingAsWithPermissions(['Country Index']);
    forgetSession();
});

/** Signs in through the kit's /login and returns the token from its cookie. */
function login(string $password): string
{
    forgetSession();

    return test()->postJson('/api/v1/login', ['login' => test()->user->username, 'password' => $password])
        ->assertOk()->getCookie('auth_token', false)->getValue();
}

function get_as(string $token, string $path = '/api/v1/countries')
{
    forgetSession();

    return test()->withToken($token)->getJson($path);
}

it('locks the account after repeated failures and unlocks after the lock time', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/login', ['login' => $this->user->username, 'password' => 'wrong'])->assertUnauthorized();
    }
    $this->postJson('/api/v1/login', ['login' => $this->user->username, 'password' => 'password'])->assertStatus(423);

    $this->travel(16)->minutes();
    login('password');
    expect(User::find($this->user->id)->locked_until)->toBeNull();
});

it('changes the password, ends older sessions and keeps this one', function () {
    $this->user->forceFill(['must_change_password' => true])->save();
    $old = login('password');
    get_as($old)->assertForbidden()->assertJsonPath('code', 'password_change_required');

    $this->withToken($old)->postJson('/api/v1/change-password', ['current_password' => 'nope', 'password' => 'N3w#secret', 'password_confirmation' => 'N3w#secret'])->assertStatus(422);
    forgetSession();
    $response = $this->withToken($old)->postJson('/api/v1/change-password', ['current_password' => 'password', 'password' => 'N3w#secret', 'password_confirmation' => 'N3w#secret'])->assertOk();

    get_as($old)->assertUnauthorized();
    get_as($response->getCookie('auth_token', false)->getValue())->assertOk();
    get_as(login('N3w#secret'))->assertOk();
    expect(json_encode(ActivityLog::all()))->not->toContain('N3w#secret');
});

it('signs a user out everywhere', function () {
    $token = login('password');
    get_as($token)->assertOk();

    actingAsWithPermissions([], 'Nobody');
    $this->postJson("/api/v1/users/{$this->user->id}/logout-everywhere")->assertForbidden();
    actingAsWithPermissions(['User Logout Everywhere'], 'Admin');
    $this->postJson("/api/v1/users/{$this->user->id}/logout-everywhere")->assertOk();

    get_as($token)->assertUnauthorized();
    get_as(login('password'))->assertOk();
});

it('shuts out a deactivated account at once', function () {
    $token = login('password');
    $this->user->forceFill(['is_active' => false])->save();

    get_as($token)->assertUnauthorized();
});

it('ends an existing token when an administrator sets a new password', function () {
    $token = login('password');
    get_as($token)->assertOk();

    $this->user->forceFill(['password' => Hash::make('Adm1n#set'), 'token_version' => $this->user->token_version + 1])->save();

    get_as($token)->assertUnauthorized();
    get_as(login('Adm1n#set'))->assertOk();
});

it('ends an existing token when sign-in is switched off for the account', function () {
    $token = login('password');
    get_as($token)->assertOk();

    $this->user->forceFill(['can_login' => false])->save();
    get_as($token)->assertUnauthorized();
});
