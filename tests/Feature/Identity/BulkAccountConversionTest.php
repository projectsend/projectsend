<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Action;
use App\Modules\Audit\ActivityLog;
use App\Modules\Identity\AuthSource;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RolePermission;
use App\Modules\Identity\Permissions\EnsureSystemRoles;
use App\Modules\Identity\Permissions\SystemRole;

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
