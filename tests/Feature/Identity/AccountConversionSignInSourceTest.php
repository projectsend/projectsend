<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\AccountConversion;
use App\Modules\Identity\AuthSource;
use App\Modules\Identity\Ldap\LdapDirectory;
use App\Modules\Identity\Ldap\LdapSettings;
use App\Modules\Identity\Permissions\EnsureSystemRoles;
use App\Modules\Identity\Permissions\SystemRole;
use App\Modules\Identity\Social\SocialAccount;
use App\Modules\Identity\Social\SocialProvider;
use App\Modules\Identity\Social\SocialSettings;
use App\Modules\Identity\StaffAccounts;
use App\Modules\Platform\Settings\Setting;
use App\Modules\Platform\Settings\Settings;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeLdapDirectory;

/*
 * A client whose password lives in a directory or at an identity provider
 * can be promoted to staff and go on signing in there. Before this, a
 * promotion always set a local password and cut the account off from the
 * credential its owner actually knows, so their next sign-in failed.
 *
 * What must stay true: the directory never creates a staff account, never
 * answers for a staff account with a password of its own, and answers for
 * a promoted one only while the installation allows it.
 */
beforeEach(function () {
    $this->admin = User::factory()->role(SystemRole::SystemAdministrator)->create();
});

function keepRoleId(SystemRole $role): int
{
    return app(EnsureSystemRoles::class)->materialize($role)->id;
}

/**
 * @param  array<string, array{password: string, name?: string, dn?: string, username?: string}>  $entries
 */
function keepDirectory(array $entries, bool $staffSignIn = true, ?string $usernameAttribute = null): FakeLdapDirectory
{
    LdapSettings::current()->forceFill([
        'active' => true,
        'host' => 'ldap.example.test',
        'base_dn' => 'dc=example,dc=test',
        'staff_sign_in' => $staffSignIn,
        'username_attribute' => $usernameAttribute,
    ])->save();

    $fake = new FakeLdapDirectory($entries);
    test()->swap(LdapDirectory::class, $fake);

    return $fake;
}

function keepDirectoryClient(string $email = 'jordan@example.test'): User
{
    $client = User::factory()->client()->create(['email' => $email]);

    $client->forceFill([
        'auth_source' => AuthSource::Ldap,
        // The entry FakeLdapDirectory finds for this address.
        'ldap_dn' => "uid={$email},ou=people,dc=example,dc=test",
        'ldap_synced_at' => now(),
    ])->save();

    return $client;
}

function keepProviderClient(SocialProvider $provider, bool $usable = true): User
{
    SocialSettings::for($provider)->forceFill([
        'provider' => $provider->value,
        'enabled' => $usable,
        'client_id' => 'client-id',
        'client_secret' => 'client-secret',
        'tenant_id' => $provider->needsTenantId() ? 'tenant-abc' : null,
        'issuer_url' => $provider->needsIssuerUrl() ? 'https://idp.example.test' : null,
    ])->save();

    $client = User::factory()->client()->create();
    $client->forceFill(['auth_source' => AuthSource::Social])->save();

    SocialAccount::query()->create([
        'user_id' => $client->id,
        'provider' => $provider->value,
        'provider_user_id' => 'subject-'.$client->id,
        'email' => $client->email,
    ]);

    return $client;
}

/*
|--------------------------------------------------------------------------
| Directory accounts
|--------------------------------------------------------------------------
*/

test('a directory client is promoted without a password when staff may use the directory', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();
    $placeholder = $client->password;

    $this->actingAs($this->admin)
        ->post("/users/convert/{$client->id}", [
            'direction' => 'to_staff',
            'role_id' => keepRoleId(SystemRole::Uploader),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $client->refresh();

    expect($client->isStaff())->toBeTrue()
        ->and($client->auth_source)->toBe(AuthSource::Ldap)
        // Nothing was written over the placeholder: there is still no
        // password here for anybody to learn.
        ->and($client->password)->toBe($placeholder);
});

test('the promoted account signs in with its directory password', function () {
    $fake = keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::Uploader));

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'wrong-pass'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($client->refresh());
    expect($client->isStaff())->toBeTrue()
        ->and($fake->calls)->toBe(2);
});

test('the promoted account signs in with its directory username too', function () {
    keepDirectory(
        ['jordan@example.test' => ['password' => 'directory-pass', 'username' => 'jordan']],
        usernameAttribute: 'uid',
    );
    $client = keepDirectoryClient();

    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::Uploader));

    $this->post('/login', ['email' => 'jordan', 'password' => 'directory-pass'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($client->refresh());
});

// The directory finds an account by address. A promoted staff account must
// still answer only to the entry it came from: if that entry goes and the
// address turns up on somebody else's, that somebody does not get staff.
test('promoted staff are refused when a different directory entry now holds their address', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();
    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::SystemAdministrator));

    keepDirectory(['jordan@example.test' => [
        'password' => 'someone-elses-pass',
        'dn' => 'uid=mallory,ou=people,dc=example,dc=test',
    ]]);

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'someone-elses-pass'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    expect($client->refresh()->ldap_dn)->toBe('uid=jordan@example.test,ou=people,dc=example,dc=test');
});

test('promoted staff still sign in when the directory spells their entry with other case or spacing', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();
    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::Uploader));

    keepDirectory(['jordan@example.test' => [
        'password' => 'directory-pass',
        'dn' => 'UID=jordan@example.test, OU=People, DC=example, DC=test',
    ]]);

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($client->refresh());
});

// A pin: clients are matched by address, as before.
test('a directory client still signs in when its entry has changed', function () {
    $client = keepDirectoryClient();

    keepDirectory(['jordan@example.test' => [
        'password' => 'directory-pass',
        'dn' => 'uid=jordan,ou=moved,dc=example,dc=test',
    ]]);

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($client->refresh());
});

test('a directory client with no recorded entry needs a password to be promoted', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();
    $client->forceFill(['ldap_dn' => null])->save();

    expect(app(AccountConversion::class)->requiresNewPassword($client))->toBeTrue()
        ->and(app(AccountConversion::class)->keepsSignInSource($client))->toBeFalse();
});

// A client created here (invited, imported, migrated) who signs in with
// the directory password is stamped with a DN but keeps `local`.
test('a local client that signs in through the directory keeps it after promotion', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = User::factory()->client()->create(['email' => 'jordan@example.test']);

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasNoErrors();
    $this->post('/logout');
    expect($client->refresh()->ldap_dn)->not->toBeNull()
        ->and(app(AccountConversion::class)->keepsSignInSource($client))->toBeTrue();

    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::Uploader));

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($client->refresh());
    expect($client->auth_source)->toBe(AuthSource::Ldap);
});

// The rule the client-only gate was there for, kept: a staff account made
// here is not reachable through a directory entry with its address.
test('staff with a password of their own still never reach the directory', function () {
    $fake = keepDirectory(['boss@example.test' => ['password' => 'directory-pass', 'username' => 'boss']], usernameAttribute: 'uid');
    User::factory()->role(SystemRole::Uploader)->create(['email' => 'boss@example.test']);

    $this->post('/login', ['email' => 'boss@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasErrors('email');
    $this->post('/login', ['email' => 'boss', 'password' => 'directory-pass'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    expect($fake->attemptedEmails)->toBe([]);
});

test('without the setting a directory client still needs a password to be promoted', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']], staffSignIn: false);
    $client = keepDirectoryClient();

    $this->actingAs($this->admin)
        ->post("/users/convert/{$client->id}", [
            'direction' => 'to_staff',
            'role_id' => keepRoleId(SystemRole::Uploader),
        ])
        ->assertInvalid('password');

    expect($client->refresh()->isClient())->toBeTrue();
});

test('switching the setting off closes the directory to promoted staff', function () {
    $fake = keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::Uploader));

    LdapSettings::current()->forceFill(['staff_sign_in' => false])->save();

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    expect($fake->calls)->toBe(0);
});

test('choosing a password at promotion moves the account to local sign-in', function () {
    $fake = keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    $this->actingAs($this->admin)
        ->post("/users/convert/{$client->id}", [
            'direction' => 'to_staff',
            'role_id' => keepRoleId(SystemRole::Uploader),
            'password' => 'correct-horse-battery-staple',
        ])
        ->assertRedirect();

    $client->refresh();

    expect($client->auth_source)->toBe(AuthSource::Local)
        ->and(Hash::check('correct-horse-battery-staple', $client->password))->toBeTrue();

    auth()->logout();

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasErrors('email');
    expect($fake->calls)->toBe(0);
});

test('a password set by an administrator later moves promoted staff to local sign-in', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::Uploader));
    app(StaffAccounts::class)->update($client->refresh(), ['password' => 'correct-horse-battery-staple']);

    expect($client->refresh()->auth_source)->toBe(AuthSource::Local);
});

test('converting back to a client leaves the directory sign-in working', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::Uploader));
    app(AccountConversion::class)->toClient($client->refresh(), $this->admin);

    $this->post('/login', ['email' => 'jordan@example.test', 'password' => 'directory-pass'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($client->refresh());
    expect($client->isClient())->toBeTrue()
        ->and($client->auth_source)->toBe(AuthSource::Ldap);
});

// Staff made to sign in through a provider have no password of any kind,
// so keeping the directory would be keeping a door that is shut.
test('a required staff provider means a directory client cannot keep the directory', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    app(Settings::class)->set(Setting::StaffSignInProvider, SocialProvider::cases()[0]->value);

    expect(app(AccountConversion::class)->keepsSignInSource($client))->toBeFalse()
        ->and(app(AccountConversion::class)->requiresNewPassword($client))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| The administrator role
|--------------------------------------------------------------------------
*/

test('a promoted account may be an administrator while another signs in with a local password', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::SystemAdministrator));

    expect($client->refresh()->role?->is_administrator)->toBeTrue()
        ->and($client->auth_source)->toBe(AuthSource::Ldap);
});

test('the administrator role is refused when nobody would be left with a local password', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    // The only administrator already depends on the directory.
    $this->admin->forceFill(['auth_source' => AuthSource::Ldap])->save();

    expect(fn () => app(AccountConversion::class)->toStaff($client, keepRoleId(SystemRole::SystemAdministrator)))
        ->toThrow(ValidationException::class);

    expect($client->refresh()->isClient())->toBeTrue();
});

test('the last administrator with a local password cannot be demoted', function () {
    $outside = User::factory()->role(SystemRole::SystemAdministrator)->create();
    $outside->forceFill(['auth_source' => AuthSource::Ldap])->save();

    $this->actingAs($outside)
        ->post("/users/convert/{$this->admin->id}", ['direction' => 'to_client'])
        ->assertSessionHasErrors('user');

    expect($this->admin->refresh()->isStaff())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Accounts an identity provider created
|--------------------------------------------------------------------------
*/

test('a provider client with a usable link is promoted without a password and keeps the link', function () {
    $provider = SocialProvider::cases()[0];
    $client = keepProviderClient($provider);

    $this->actingAs($this->admin)
        ->post("/users/convert/{$client->id}", [
            'direction' => 'to_staff',
            'role_id' => keepRoleId(SystemRole::Uploader),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $client->refresh();

    expect($client->isStaff())->toBeTrue()
        ->and($client->auth_source)->toBe(AuthSource::Social)
        ->and(SocialAccount::query()->where('user_id', $client->id)->count())->toBe(1);
});

test('a provider client whose only link is to a provider that is off still needs a password', function () {
    $client = keepProviderClient(SocialProvider::cases()[0], usable: false);

    $this->actingAs($this->admin)
        ->post("/users/convert/{$client->id}", [
            'direction' => 'to_staff',
            'role_id' => keepRoleId(SystemRole::Uploader),
        ])
        ->assertInvalid('password');

    expect($client->refresh()->isClient())->toBeTrue();
});

test('the convert screen says which accounts can keep their sign-in', function () {
    keepDirectory(['jordan@example.test' => ['password' => 'directory-pass']]);
    $client = keepDirectoryClient();

    $this->actingAs($this->admin)->get('/users/convert?direction=to_staff')
        ->assertInertia(fn ($page) => $page
            ->where('accounts.0.id', $client->id)
            ->where('accounts.0.keeps_sign_in_source', true)
            ->where('accounts.0.requires_new_password', false));
});

/*
|--------------------------------------------------------------------------
| The setting
|--------------------------------------------------------------------------
*/

test('the setting is off by default and saved from the LDAP settings screen', function () {
    expect(LdapSettings::current()->staff_sign_in)->toBeFalse();

    // Sign-in settings ask for the password again before a change.
    confirmPassword($this->admin);

    $this->actingAs($this->admin)->patch('/system/settings/ldap', [
        'active' => true,
        'host' => 'ldap.example.test',
        'port' => 389,
        'encryption' => 'tls',
        'base_dn' => 'dc=example,dc=test',
        'email_attribute' => 'mail',
        'name_attribute' => 'cn',
        'auto_provision' => false,
        'auto_approve' => false,
        'staff_sign_in' => true,
    ])->assertSessionHasNoErrors();

    expect(LdapSettings::current()->staff_sign_in)->toBeTrue();

    $this->actingAs($this->admin)->get('/system/settings/ldap')
        ->assertInertia(fn ($page) => $page->where('ldap.staff_sign_in', true));
});
