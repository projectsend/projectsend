<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Action;
use App\Modules\Audit\ActivityLog;
use App\Modules\Identity\AuthSource;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Notifications\ResetPasswordNotification;
use App\Modules\Identity\Models\RolePermission;
use App\Modules\Identity\Permissions\EnsureSystemRoles;
use App\Modules\Identity\Permissions\SystemRole;
use App\Modules\Identity\Social\SocialProvider;
use App\Modules\Platform\Settings\Setting;
use App\Modules\Platform\Settings\Settings;
use Illuminate\Support\Facades\Notification;

/*
 * Several accounts in one request. Each goes through the same guard and
 * the same conversion as from its own row; what this adds is a role per
 * account and a report of who was left out.
 */
beforeEach(function () {
    $this->admin = User::factory()->role(SystemRole::SystemAdministrator)->create();
});

function bulkRoleId(SystemRole $role): int
{
    return app(EnsureSystemRoles::class)->materialize($role)->id;
}

test('selected clients are promoted, each to the role allocated to it', function () {
    [$first, $second, $third] = User::factory()->client()->count(3)->create()->all();
    $untouched = User::factory()->client()->create();

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => [$first->id, $second->id, $third->id],
            'role_id' => bulkRoleId(SystemRole::Uploader),
            'roles' => [$second->id => bulkRoleId(SystemRole::AccountManager)],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect()
        ->assertSessionHas('conversion_report', fn (array $report): bool => count($report['converted']) === 3
            && $report['skipped'] === []
            && $report['missing'] === 0);

    expect($first->refresh()->isStaff())->toBeTrue()
        ->and($first->role?->name)->toBe(SystemRole::Uploader->value)
        ->and($second->refresh()->role?->name)->toBe(SystemRole::AccountManager->value)
        ->and($third->refresh()->role?->name)->toBe(SystemRole::Uploader->value)
        ->and($untouched->refresh()->isClient())->toBeTrue();

    // One audit entry per account, as from its own row.
    expect(ActivityLog::query()->where('action', Action::AccountConvertedToStaff->value)->count())->toBe(3);
});

test('selected staff are demoted', function () {
    [$first, $second] = User::factory()->role(SystemRole::Uploader)->count(2)->create()->all();

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_client',
            'ids' => [$first->id, $second->id],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($first->refresh()->isClient())->toBeTrue()
        ->and($second->refresh()->isClient())->toBeTrue()
        ->and($first->role?->name)->toBe(SystemRole::Client->value);
});

test('an account that needs a password is left out and the rest are converted', function () {
    $plain = User::factory()->client()->create();
    $directory = User::factory()->client()->create(['name' => 'Jordan Directory']);
    $directory->forceFill(['auth_source' => AuthSource::Ldap])->save();

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => [$plain->id, $directory->id],
            'role_id' => bulkRoleId(SystemRole::Uploader),
        ])
        ->assertRedirect()
        ->assertSessionHas('conversion_report', fn (array $report): bool => count($report['converted']) === 1
            && count($report['skipped']) === 1
            && $report['skipped'][0]['id'] === $directory->id
            && $report['skipped'][0]['name'] === 'Jordan Directory');

    expect($plain->refresh()->isStaff())->toBeTrue()
        ->and($directory->refresh()->isClient())->toBeTrue()
        ->and($directory->auth_source)->toBe(AuthSource::Ldap);
});

test('a refused account does not stop the others', function () {
    $staff = User::factory()->role(SystemRole::Uploader)->create();

    // Your own account is refused by the single conversion too.
    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_client',
            'ids' => [$this->admin->id, $staff->id],
        ])
        ->assertRedirect()
        ->assertSessionHas('conversion_report', fn (array $report): bool => count($report['converted']) === 1
            && $report['skipped'][0]['id'] === $this->admin->id);

    expect($this->admin->refresh()->isStaff())->toBeTrue()
        ->and($staff->refresh()->isClient())->toBeTrue();
});

test('an id that is not an account of the right kind is counted, not named', function () {
    $client = User::factory()->client()->create();
    $staff = User::factory()->role(SystemRole::Uploader)->create();

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            // A staff id and one that does not exist.
            'ids' => [$client->id, $staff->id, 999999],
            'role_id' => bulkRoleId(SystemRole::Uploader),
        ])
        ->assertRedirect()
        ->assertSessionHas('conversion_report', fn (array $report): bool => count($report['converted']) === 1
            && $report['skipped'] === []
            && $report['missing'] === 2);
});

test('a role the actor may not grant refuses the whole batch', function () {
    $role = Role::query()->create(['name' => 'User Manager '.uniqid()]);

    foreach (['manage_users', 'edit_users', 'edit_clients', 'create_users', 'create_clients'] as $permission) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission' => $permission]);
    }

    $manager = User::factory()->create(['role_id' => $role->id]);
    [$first, $second] = User::factory()->client()->count(2)->create()->all();

    $this->actingAs($manager)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => [$first->id, $second->id],
            'role_id' => $role->id,
            'roles' => [$second->id => bulkRoleId(SystemRole::SystemAdministrator)],
        ])
        ->assertInvalid("roles.{$second->id}");

    // Validation comes before any conversion, so neither moved.
    expect($first->refresh()->isClient())->toBeTrue()
        ->and($second->refresh()->isClient())->toBeTrue();
});

test('a batch needs the same permissions as a single conversion', function () {
    $role = Role::query()->create(['name' => 'Half '.uniqid()]);

    foreach (['manage_users', 'edit_users', 'edit_clients'] as $permission) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission' => $permission]);
    }

    $actor = User::factory()->create(['role_id' => $role->id]);
    $client = User::factory()->client()->create();
    $staff = User::factory()->role(SystemRole::Uploader)->create();

    $this->actingAs($actor)
        ->post('/users/convert/bulk', ['direction' => 'to_staff', 'ids' => [$client->id], 'role_id' => $role->id])
        ->assertForbidden();

    $this->actingAs($actor)
        ->post('/users/convert/bulk', ['direction' => 'to_client', 'ids' => [$staff->id]])
        ->assertForbidden();

    expect($client->refresh()->isClient())->toBeTrue()
        ->and($staff->refresh()->isStaff())->toBeTrue();
});

test('a batch is limited in size and needs at least one account', function () {
    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', ['direction' => 'to_client', 'ids' => []])
        ->assertInvalid('ids');

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', ['direction' => 'to_client', 'ids' => range(1, 101)])
        ->assertInvalid('ids');
});

test('the report is shown once on the convert screen', function () {
    $client = User::factory()->client()->create();

    $this->actingAs($this->admin)
        ->followingRedirects()
        ->from('/users/convert?direction=to_staff')
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => [$client->id],
            'role_id' => bulkRoleId(SystemRole::Uploader),
        ])
        ->assertInertia(fn ($page) => $page
            ->component('users/convert')
            ->where('report.converted.0.id', $client->id)
            ->where('report.converted.0.role', SystemRole::Uploader->value));

    $this->actingAs($this->admin)->get('/users/convert')
        ->assertInertia(fn ($page) => $page->where('report', null));
});

test('ten accounts are converted with three of them on a role of their own', function () {
    $clients = User::factory()->client()->count(10)->create();
    $manager = bulkRoleId(SystemRole::AccountManager);
    $clientManager = bulkRoleId(SystemRole::ClientManager);

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => $clients->pluck('id')->all(),
            'role_id' => bulkRoleId(SystemRole::Uploader),
            'roles' => [
                $clients[2]->id => $manager,
                $clients[5]->id => $manager,
                $clients[7]->id => $clientManager,
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('conversion_report', fn (array $report): bool => count($report['converted']) === 10);

    $roles = User::query()->whereKey($clients->pluck('id'))->with('role')->get()
        ->countBy(fn (User $user): string => (string) $user->role?->name);

    expect($roles->all())->toEqualCanonicalizing([
        SystemRole::Uploader->value => 7,
        SystemRole::AccountManager->value => 2,
        SystemRole::ClientManager->value => 1,
    ]);
});

/*
|--------------------------------------------------------------------------
| Moving a batch to local passwords
|--------------------------------------------------------------------------
|
| The batch still never sets a password. Each person whose password lived
| somewhere else is emailed a link and chooses their own.
|
*/

test('a batch can move directory accounts to a password each person chooses', function () {
    Notification::fake();

    $directory = User::factory()->client()->create();
    $directory->forceFill(['auth_source' => AuthSource::Ldap])->save();
    $placeholder = $directory->password;

    $local = User::factory()->client()->create();
    $localPassword = $local->password;

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => [$directory->id, $local->id],
            'role_id' => bulkRoleId(SystemRole::Uploader),
            'sign_in' => 'link',
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('conversion_report', fn (array $report): bool => count($report['converted']) === 2
            && $report['skipped'] === []
            && $report['emailed'] === 1
            && $report['not_emailed'] === []);

    $directory->refresh();

    // The account that was left out without this mode is converted, is
    // local now, and nobody has been handed a password for it.
    expect($directory->isStaff())->toBeTrue()
        ->and($directory->auth_source)->toBe(AuthSource::Local)
        ->and($directory->password)->toBe($placeholder);

    Notification::assertSentTo($directory, ResetPasswordNotification::class, fn (ResetPasswordNotification $mail): bool => $mail->promoted);

    // A password of their own is kept, so there is nothing to send.
    expect($local->refresh()->isStaff())->toBeTrue()
        ->and($local->password)->toBe($localPassword);

    Notification::assertNotSentTo($local, ResetPasswordNotification::class);
});

test('without that choice nobody is emailed', function () {
    Notification::fake();

    $client = User::factory()->client()->create();

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => [$client->id],
            'role_id' => bulkRoleId(SystemRole::Uploader),
        ])
        ->assertSessionHasNoErrors();

    Notification::assertNothingSent();
});

// Staff made to sign in through a provider have no password at all, so a
// link to set one would lead nowhere.
test('password links are refused where staff must sign in through a provider', function () {
    Notification::fake();
    app(Settings::class)->set(Setting::StaffSignInProvider, SocialProvider::cases()[0]->value);

    $client = User::factory()->client()->create();
    $client->forceFill(['auth_source' => AuthSource::Ldap])->save();

    $this->actingAs($this->admin)
        ->post('/users/convert/bulk', [
            'direction' => 'to_staff',
            'ids' => [$client->id],
            'role_id' => bulkRoleId(SystemRole::Uploader),
            'sign_in' => 'link',
        ])
        ->assertInvalid('sign_in');

    expect($client->refresh()->isClient())->toBeTrue();
    Notification::assertNothingSent();

    $this->actingAs($this->admin)->get('/users/convert')
        ->assertInertia(fn ($page) => $page->where('password_links_available', false));
});
