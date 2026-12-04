<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Models\User;
use App\Modules\Audit\Action;
use App\Modules\Audit\ActivityLogger;
use App\Modules\Files\Access\StaffLibraryScope;
use App\Modules\Files\Models\Folder;
use App\Modules\Identity\Ldap\LdapSettings;
use App\Modules\Identity\Models\Role;
use App\Modules\Mcp\OAuth\Grants;
use App\Modules\Platform\Seats\SeatAllowance;
use App\Modules\Identity\Permissions\SystemRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Modules\Identity\Social\ProviderLinks;
use App\Modules\Identity\Social\SocialAccount;
use App\Modules\Identity\Social\SocialSettings;

/**
 * Moving an account between the two populations: a staff member becomes a
 * client, or a client becomes a staff member.
 *
 * The two populations share one `users` table and are told apart by
 * `type`, so a conversion is a small write — which is exactly why it needs
 * a service. The authority questions it has to answer ("may this actor
 * touch this account", "may they grant this role", "does this leave the
 * installation without an administrator") are the same ones creating and
 * deleting a staff account ask, and they already have one answer in
 * StaffAccounts. This calls that rather than restating it.
 *
 * What it deletes is deliberately minimal: only what would be unsafe or
 * wrong for the new type. Group memberships, file assignments and custom
 * field values survive untouched and inert — `Group::members()` and the
 * client scopes filter on `type`, so they stop being read while the
 * account is staff and start again if it is converted back. That is what
 * makes a round trip restore the account rather than approximate it.
 */
class AccountConversion
{
    private ?bool $directoryServesStaff = null;

    public function __construct(
        private readonly StaffAccounts $accounts,
        private readonly ActivityLogger $activity,
        private readonly StaffLibraryScope $library,
        private readonly SeatAllowance $seats,
        private readonly StaffSignInPolicy $signIn,
    ) {}

    /**
     * @throws ValidationException
     */
    public function guardToClient(User $actor, User $target): void
    {
        // A conversion makes an account of the other kind, so it needs what
        // making one needs. The route asks edit_users and edit_clients,
        // which are about changing accounts that exist.
        abort_unless($actor->can('create_clients'), 403);

        // The mirror of the promotion above: a demotion takes a client
        // seat and frees a staff one.
        $this->seats->guardClient();

        $this->guardSelf($actor, $target);

        // Only on this direction. "Could the actor have granted the
        // target's current role" is a real question when the target is
        // staff, because their role *is* authority over this installation.
        // Asking it of a client is meaningless: the Client system role
        // grants `upload` and `create_own_folders`, so a User Manager who
        // happens not to hold `upload` would be refused permission to
        // promote anybody — a refusal about nothing.
        $this->accounts->guardTarget($actor, $target);

        // Belt and braces: through this screen it cannot fire, because
        // demoting the sole active administrator requires an actor who is
        // themselves an active administrator (guardTarget above), which
        // would make two. It is kept because AccountConversion is a service
        // and the next caller may not have that property.
        //
        // StaffAccounts phrases this refusal on the `role_id` key, because
        // its callers are forms with a role picker. This one is not — a
        // demotion has no role field — so the message would otherwise land
        // on a key nothing renders and the refusal would look like a
        // silent no-op.
        try {
            $this->accounts->guardLastAdministrator(
                $target,
                removesAdmin: $this->accounts->isAdministratorRole($target->role_id),
            );
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([
                'user' => $e->validator->errors()->first('role_id'),
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    public function guardToStaff(User $actor, User $target): void
    {
        // See guardToClient(): promoting a client makes a staff account.
        abort_unless($actor->can('create_users'), 403);

        $this->guardSelf($actor, $target);

        // A promotion takes a staff seat. It frees a client one at the same
        // moment, so the two caps move in opposite directions and only the
        // one being filled can refuse. Asked in the guard rather than in
        // toStaff() so a refusal happens before the transaction opens.
        $this->seats->guardStaff();

        // No guardTarget here — see guardToClient(). It asks "could the
        // actor have granted the target's role", which is meaningless of
        // a client; what limits a promotion is the role being *granted*,
        // and the caller enforces that by validating role_id against
        // StaffAccounts::assignableRoleIds().
        //
        // That answers the question about the role. It does not answer
        // the one about the target, and the target here is a client
        // account: the same object every other route that binds one
        // holds to the actor's own roster. A promotion is the most
        // far-reaching thing that can be done to a client — it takes
        // their portal access away, makes their assignments inert, and
        // leaves them holding staff permissions the actor chose — so
        // reaching one outside that roster through this door and no
        // other is not a rule, it is a gap. 404 rather than 403, like
        // the clients routes and like the isClient() check the caller
        // makes on the way in: a client this staff member may not manage
        // should not be distinguishable from one that is not there.
        abort_unless($this->library->canAssignClient($actor, $target), 404);

        // An account request is not an account yet. Approving one is a
        // deliberate decision with its own screen and its own audit entry;
        // letting a conversion imply it would hide that decision inside an
        // unrelated tool.
        if ($target->account_requested) {
            throw ValidationException::withMessages([
                'user' => __('Approve or deny this account request before converting it.'),
            ]);
        }
    }

    /**
     * Whether this account can go on signing in the way it does today
     * once it is staff, so a promotion does not have to give it a password.
     *
     * A client this installation did not choose a password for has a
     * 64-character random one nobody has ever seen -- see LdapProvisioner
     * and SocialProvisioner. Something else holds the credential that
     * signs them in, and on an installation whose passwords live in a
     * directory or an identity provider that is the point: handing such a
     * person a second, local password at promotion is what broke their
     * sign-in, because they went on typing the one they know.
     *
     * A directory account keeps the directory when the installation lets
     * promoted staff use it (LdapSettings::allowsStaffSignIn()), unless
     * staff are made to sign in through a provider, where no password of
     * any kind is accepted.
     *
     * A provider-created account keeps its provider when it holds a link
     * staff can actually use: the one staff are required to use when there
     * is one, otherwise any provider that is switched on.
     */
    public function keepsSignInSource(User $target): bool
    {
        $required = $this->signIn->configuredProvider();

        if ($this->signsInThroughDirectory($target)) {
            // Read once: the convert screen asks this of every row.
            $this->directoryServesStaff ??= LdapSettings::current()->allowsStaffSignIn();

            // Once staff, the account answers only to the entry recorded
            // here (LdapAuthenticator::attempt()). With none recorded it
            // would answer to nothing, so it needs a password instead.
            return $required === null && $this->directoryServesStaff && $target->ldap_dn !== null;
        }

        if ($target->auth_source !== AuthSource::Social) {
            return false;
        }

        return SocialAccount::query()
            ->where('user_id', $target->getKey())
            ->get()
            ->contains(fn (SocialAccount $link): bool => $required !== null
                ? $link->provider === $required
                : SocialSettings::for($link->provider)->usable());
    }

    /**
     * Whether promoting this account has to set a local password.
     *
     * Only when nothing else will sign it in afterwards. Without the
     * setting above a directory account's two ways in would be a password
     * nobody knows and a directory nobody asks, and the screen would have
     * reported success; a provider-created account with no usable link is
     * in the same place.
     */
    public function requiresNewPassword(User $target): bool
    {
        return ($target->auth_source !== AuthSource::Local || $this->signsInThroughDirectory($target))
            && ! $this->keepsSignInSource($target);
    }

    /**
     * Whether the directory is what signs this client in today.
     *
     * Not only `ldap`: a client created here (invited, imported, migrated
     * from v1) who signs in with the directory password keeps `local` and
     * is stamped with an `ldap_dn` (LdapAuthenticator::stamp()). That stamp
     * is written only after a bind with a verified address, or by
     * provisioning and sync on `ldap` accounts, so it is proof, not a guess.
     */
    private function signsInThroughDirectory(User $target): bool
    {
        return $target->auth_source === AuthSource::Ldap
            || ($target->auth_source === AuthSource::Local && $target->isClient() && $target->ldap_dn !== null);
    }

    /**
     * An installation must keep one administrator whose password is
     * checked here.
     *
     * A directory or a provider can be unreachable, misconfigured or
     * switched off, and an administrator is who repairs that. So the
     * administrator role goes to an account that keeps an outside sign-in
     * only while another active administrator has a password of their own.
     *
     * @throws ValidationException
     */
    private function guardOutsideAdministrator(User $target, int $roleId): void
    {
        if (! $this->accounts->isAdministratorRole($roleId) || $this->accounts->hasLocalAdministrator(except: $target)) {
            return;
        }

        throw ValidationException::withMessages([
            'role_id' => __('Set a password for this account, or choose another role. At least one administrator must be able to sign in with a password stored here.'),
        ]);
    }

    /**
     * Converting yourself strips your own access halfway through the
     * request that does it.
     *
     * @throws ValidationException
     */
    private function guardSelf(User $actor, User $target): void
    {
        if ($target->is($actor)) {
            throw ValidationException::withMessages([
                'user' => __('You cannot convert your own account.'),
            ]);
        }
    }

    /**
     * @param  User  $handFoldersTo  who takes over the folders the account
     *                               created as staff
     * @return array{api_tokens_revoked: int, assigned_clients_cleared: int, folders_handed_over: int}
     */
    public function toClient(User $target, User $handFoldersTo): array
    {
        $oldRoleName = $target->role?->name;

        return DB::transaction(function () use ($target, $oldRoleName, $handFoldersTo): array {
            // The API is staff-only (EnsureStaffToken), so a demoted
            // account holding a live bearer token would keep staff-level
            // API access that no screen in the app would ever show. This is
            // the one thing per-request type checks cannot catch.
            $tokensRevoked = $target->tokens()->count();
            $target->tokens()->delete();
            app(Grants::class)->revokeAllFor($target, 'account converted');

            // A client does not manage clients.
            $assignmentsCleared = $target->assignedClients()->count();
            $target->assignedClients()->detach();

            // A client sees every folder they created (Folder::
            // scopeVisibleToClient reads created_by as "a folder I made in
            // the portal"), and every file directly inside it. Folders made
            // as staff hold other people's files, other clients' among
            // them, so they go to the staff member doing the conversion,
            // as an account's content does when it is deleted with
            // "reassign". The files this person uploaded stay theirs.
            $foldersHandedOver = Folder::query()->where('created_by', $target->id)
                ->update(['created_by' => $handFoldersTo->id]);

            // The role has to move with the type. PermissionChecker reads
            // only the role and never the type, and several routes are
            // gated on `can:` without the `staff` middleware — so a
            // type=client row still carrying an administrator role would
            // hold every permission.
            $target->forceFill([
                'type' => UserType::Client,
                'role_id' => $this->clientRoleId(),
                'account_requested' => false,
                // A staff dashboard preference means nothing to a client.
                'dashboard_columns' => null,
            ])->save();

            // After the type changed, so the provider staff must use is
            // read for what the account is now.
            app(ProviderLinks::class)->endAllFor($target);

            $this->activity->log(Action::AccountConvertedToClient, subject: $target, context: [
                'from_role' => $oldRoleName,
                'api_tokens_revoked' => $tokensRevoked,
                'assigned_clients_cleared' => $assignmentsCleared,
                'folders_handed_over' => $foldersHandedOver,
            ]);

            return [
                'api_tokens_revoked' => $tokensRevoked,
                'assigned_clients_cleared' => $assignmentsCleared,
                'folders_handed_over' => $foldersHandedOver,
            ];
        });
    }

    /**
     * @param  list<int>  $assignedClients
     * @param  bool  $passwordToFollow  move the account to a local
     *                                  password without setting one here
     * @return array{managed_by_cleared: int}
     */
    public function toStaff(
        User $target,
        int $roleId,
        array $assignedClients = [],
        ?string $password = null,
        bool $passwordToFollow = false,
    ): array {
        $newPassword = is_string($password) && $password !== '' ? $password : null;

        // Enforced here and not only in the controller's rules, because
        // this is the invariant ("a staff account must have a credential
        // that will actually sign it in"), not a form's opinion.
        // Outside the transaction so a refusal writes nothing.
        //
        // $passwordToFollow is the caller's promise that the person is
        // being sent a link to choose one (BulkAccountConversion). The
        // account is then local with a placeholder nobody knows until
        // they use it, and "Forgot your password?" gives them another.
        if ($newPassword === null && ! $passwordToFollow && $this->requiresNewPassword($target)) {
            throw ValidationException::withMessages([
                'password' => $this->signsInThroughDirectory($target)
                    ? __('Set a password for this account. It signs in through your directory today, and staff accounts cannot do that on this installation.')
                    : __('Set a password for this account. It has never had one, and it has no connected provider that staff can sign in with.'),
            ]);
        }

        // No password chosen and none needed: the account goes on signing
        // in where it does today. A password chosen is the administrator
        // deciding it signs in here from now on.
        // A local client that signs in through the directory moves to
        // `ldap` here, or servesAccount() would refuse it once it is staff.
        $source = match (true) {
            $newPassword !== null || $passwordToFollow => AuthSource::Local,
            $this->signsInThroughDirectory($target) && $this->keepsSignInSource($target) => AuthSource::Ldap,
            default => $target->auth_source,
        };

        if ($source !== AuthSource::Local) {
            $this->guardOutsideAdministrator($target, $roleId);
        }

        return DB::transaction(function () use ($target, $roleId, $assignedClients, $newPassword, $source): array {
            // Normally a no-op — the token screens are staff-gated — but
            // the rule worth holding is "a conversion invalidates every
            // credential scoped to the old identity", which stays true the
            // day client tokens exist -- and AI assistant connections are
            // client tokens already.
            $target->tokens()->delete();
            app(Grants::class)->revokeAllFor($target, 'account converted');

            // They are no longer somebody's assigned client; leaving the
            // rows would place a staff account inside another staff
            // member's client scope.
            $managedByCleared = DB::table('staff_client_assignments')
                ->where('client_id', $target->id)
                ->delete();

            $target->forceFill([
                'type' => UserType::Staff,
                'role_id' => $roleId,
                'account_requested' => false,
                // Where the credential lives from now on. With a password
                // set above it is this application, and leaving the old
                // stamp would claim their credential lives somewhere
                // nothing will ever ask. Without one the stamp is kept on
                // purpose: for a directory account it is what lets the
                // directory go on answering (LdapAuthenticator::
                // servesAccount()), and for a provider-created one it is
                // what keeps its links below.
                // `ldap_dn` is kept either way: it is the record of where
                // the account came from.
                'auth_source' => $source,
                // Only client accounts carry an expiry, and no staff screen
                // shows one. Kept, it would switch a staff member off on a
                // date nobody who manages staff can see or change.
                'expires_at' => null,
            ]);

            if ($newPassword !== null) {
                $target->password = $newPassword;
            }

            $target->save();

            app(ProviderLinks::class)->endAllFor($target);

            // Reused rather than re-derived: this is what clears the roster
            // for a role that is not client-scoped.
            $this->accounts->syncAssignedClients($target, $roleId, $assignedClients);

            $target->load('role');

            $this->activity->log(Action::AccountConvertedToStaff, subject: $target, context: [
                'role' => $target->role?->name,
                'managed_by_cleared' => $managedByCleared,
                'sign_in' => $source->value,
            ]);

            return ['managed_by_cleared' => $managedByCleared];
        });
    }

    private function clientRoleId(): int
    {
        $id = Role::query()->where('name', SystemRole::Client->value)->value('id');

        // EnsureSystemRoles guarantees this exists; a null here means the
        // installation is broken in a way this screen cannot repair.
        abort_if($id === null, 500, 'The Client system role is missing.');

        return (int) $id;
    }
}
