<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Api\Auth\ApiTokens;
use App\Modules\Files\Access\StaffLibraryScope;
use App\Modules\Files\DeletedAccountContent;
use App\Modules\Identity\AccountConversion;
use App\Modules\Identity\BulkAccountConversion;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\StaffAccounts;
use App\Modules\Identity\StaffSignInPolicy;
use App\Modules\Identity\UserType;
use App\Support\Pagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Moving an account between staff and clients.
 *
 * Both editions since 2.2.0, by the same route group as every other
 * staff-account screen: whoever may create a staff account may promote
 * one, and a managed installation limits that by seats rather than by
 * closing the screen — AccountConversion asks SeatAllowance on both
 * directions, because a promotion spends a staff seat and a demotion
 * spends a client one.
 *
 * The rules live in AccountConversion, which calls StaffAccounts for the
 * authority questions. This controller is the request shape and the
 * response, plus the counts the confirmation dialog needs in order to say
 * what it is about to do — which is the whole safety story of the feature,
 * so the numbers are computed in bulk for the page rather than per row.
 */
class AccountConversionController extends Controller
{
    /**
     * The most accounts one request converts. The screen lists 25 to a
     * page and selects within it; this is the ceiling for anything else
     * that posts here, so one request cannot hold a worker for the whole
     * client list.
     */
    private const BULK_LIMIT = 100;

    public function __construct(
        private readonly AccountConversion $conversion,
        private readonly StaffAccounts $accounts,
        private readonly DeletedAccountContent $accountContent,
        private readonly ApiTokens $apiTokens,
        private readonly StaffLibraryScope $library,
        private readonly StaffSignInPolicy $staffSignIn,
    ) {}

    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'direction' => ['nullable', Rule::in(['to_client', 'to_staff'])],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $direction = $validated['direction'] ?? 'to_client';
        $search = $validated['search'] ?? null;
        $actor = $this->actor($request);

        // Narrowed for the direction that lists clients, by the same rule
        // store() refuses one with: AccountConversion::guardToStaff() aborts
        // 404 unless StaffLibraryScope::canAssignClient() allows the target,
        // and clients() is that same method's listing half. Without this a
        // client-scoped staff member was refused the promotion and then
        // shown the person's name and address in the list it was refused
        // from. Staff are not narrowed: whoever may demote a staff member
        // may see the staff roster, which is what assignableRoles() and
        // guardTarget() already decide on the write side.
        $accounts = ($direction === 'to_client'
            ? User::query()->where('type', UserType::Staff)
            : $this->library->clients($actor))
            ->with('role')
            ->when($search, fn (Builder $query, string $term) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        // One query each for the page, never one per row — this screen
        // paginates 25 at a time.
        $ids = $accounts->pluck('id');
        $content = $this->accountContent->summarizeMany($ids);
        $tokens = $this->apiTokens->summarizeMany($ids);
        $memberships = $this->groupMembershipCounts($ids);
        $shared = $this->fileAssignmentCounts($ids);
        $managedBy = $this->managedByCounts($ids);
        $manages = $this->managesCounts($ids);

        $activeAdminCount = $this->accounts->activeAdministratorCount();

        $accounts->through(fn (User $user): array => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->name,
            'active' => $user->active,
            'account_requested' => $user->account_requested,
            'is_self' => $user->is($actor),
            'is_last_administrator' => $user->active
                && $this->accounts->isAdministratorRole($user->role_id)
                && $activeAdminCount === 1,
            // Drives the password field from optional to required, so the
            // form says why before it refuses rather than after.
            'requires_new_password' => $this->conversion->requiresNewPassword($user),
            // Whether the form may offer "keep signing in the way they do
            // today" instead of a password, which is what an installation
            // whose passwords live in a directory or a provider wants.
            'keeps_sign_in_source' => $this->conversion->keepsSignInSource($user),
            // Which of the two reasons it is required, so the form can say
            // the true one.
            'auth_source' => $user->auth_source->value,
            // Everything the confirmation dialog enumerates, so it can name
            // real numbers rather than say "some data may be affected".
            'consequences' => [
                'api_tokens' => $tokens[$user->id]['total'] ?? 0,
                'assigned_clients' => $manages[$user->id] ?? 0,
                'managed_by' => $managedBy[$user->id] ?? 0,
                'group_memberships' => $memberships[$user->id] ?? 0,
                'files_shared_with_them' => $shared[$user->id] ?? 0,
                'content' => $content[$user->id] ?? ['files' => 0, 'folders' => 0],
            ],
        ]);

        return Inertia::render('users/convert', [
            'direction' => $direction,
            'filters' => ['search' => $search],
            'accounts' => $accounts->items(),
            'pagination' => Pagination::meta($accounts),
            'roles' => $this->accounts->assignableRoles($actor)
                ->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'is_system' => $role->is_system,
                    'client_scoped' => $role->client_scoped,
                ])->all(),
            // Narrowed like `roles` beside it: the picker offers what this
            // actor may hand out, which is what store() will accept.
            'clients' => User::query()->whereIn('id', $this->accounts->assignableClientIds($actor))->orderBy('name')->get()
                ->map(fn (User $client): array => ['id' => $client->id, 'name' => $client->name])
                ->values()->all(),
            // What the last batch did, once: who was converted and, more
            // to the point, who was not and why.
            'report' => $request->session()->get('conversion_report'),
            // Whether a batch may move accounts to local passwords.
            'password_links_available' => $this->staffSignIn->configuredProvider() === null,
        ]);
    }

    public function store(Request $request, User $user): RedirectResponse
    {
        $actor = $this->actor($request);

        $direction = $request->validate([
            'direction' => ['required', Rule::in(['to_client', 'to_staff'])],
        ])['direction'];

        if ($direction === 'to_client') {
            abort_unless($user->isStaff(), 404);

            $this->conversion->guardToClient($actor, $user);
            $this->conversion->toClient($user, $actor);

            return back()->with('success', __('Account converted to a client.'));
        }

        abort_unless($user->isClient(), 404);

        $this->conversion->guardToStaff($actor, $user);

        $validated = $request->validate([
            'role_id' => ['required', 'integer', Rule::in($this->accounts->assignableRoleIds($actor))],
            'assigned_clients' => ['array'],
            'assigned_clients.*' => [
                'integer',
                // Reach, not a label: see StaffAccounts::assignableClientIds.
                Rule::in($this->accounts->assignableClientIds($actor)),
                Rule::notIn([$user->id]),
            ],
            // Required only when nothing else will sign the account in
            // once it is staff; see AccountConversion::requiresNewPassword().
            // The service refuses it too, so a future caller cannot skip
            // it. Left blank where it is optional, the account keeps the
            // sign-in it has.
            'password' => $this->conversion->requiresNewPassword($user)
                ? ['required', 'string', Password::defaults()]
                : ['nullable', Password::defaults()],
        ]);

        $this->conversion->toStaff(
            $user,
            (int) $validated['role_id'],
            array_values($validated['assigned_clients'] ?? []),
            $validated['password'] ?? null,
        );

        return back()->with('success', __('Account converted to staff.'));
    }

    /**
     * Convert every selected account, each by the rules of store().
     *
     * Roles are allocated per account: `role_id` is the role for the
     * batch, and `roles` names a different one for any account that should
     * not get it, keyed by account id. Both are held to what this actor
     * may grant.
     *
     * The accounts are looked up through the same listings index() shows,
     * so an id this actor could not have seen on the screen is counted as
     * missing rather than named in the report.
     */
    public function bulk(Request $request, BulkAccountConversion $bulk): RedirectResponse
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'direction' => ['required', Rule::in(['to_client', 'to_staff'])],
            'ids' => ['required', 'array', 'min:1', 'max:'.self::BULK_LIMIT],
            'ids.*' => ['integer', 'distinct'],
        ]);

        /** @var list<int> $ids */
        $ids = array_map(intval(...), array_values($validated['ids']));

        if ($validated['direction'] === 'to_client') {
            // Asked once for the batch, so lacking it is a 403 like the
            // single conversion's rather than a report of forty refusals.
            abort_unless($actor->can('create_clients'), 403);

            $targets = User::query()->where('type', UserType::Staff)->whereKey($ids)->orderBy('name')->get();

            $report = $bulk->toClient($actor, $targets, count($ids) - $targets->count());
        } else {
            abort_unless($actor->can('create_users'), 403);

            $assignable = $this->accounts->assignableRoleIds($actor);

            $staff = $request->validate([
                'role_id' => ['required', 'integer', Rule::in($assignable)],
                'roles' => ['array'],
                'roles.*' => ['integer', Rule::in($assignable)],
                // `keep` leaves each account signing in where it does;
                // `link` moves the batch to local passwords and emails
                // each person a link to choose theirs. Not offered where
                // staff must use a provider: no password is accepted there.
                'sign_in' => ['sometimes', Rule::in($this->staffSignIn->configuredProvider() === null ? ['keep', 'link'] : ['keep'])],
                'assigned_clients' => ['array'],
                'assigned_clients.*' => [
                    'integer',
                    Rule::in($this->accounts->assignableClientIds($actor)),
                    // An account in the batch is about to stop being a
                    // client, so it cannot also be on a roster.
                    Rule::notIn($ids),
                ],
            ]);

            $roles = [];

            foreach ($staff['roles'] ?? [] as $accountId => $roleId) {
                // Only for accounts in this batch; anything else in the
                // map is noise, not an instruction.
                if (in_array((int) $accountId, $ids, true)) {
                    $roles[(int) $accountId] = (int) $roleId;
                }
            }

            $targets = $this->library->clients($actor)->whereKey($ids)->orderBy('name')->get();

            $report = $bulk->toStaff(
                $actor,
                $targets,
                (int) $staff['role_id'],
                $roles,
                array_map(intval(...), array_values($staff['assigned_clients'] ?? [])),
                count($ids) - $targets->count(),
                emailPasswordLinks: ($staff['sign_in'] ?? 'keep') === 'link',
            );
        }

        $converted = count($report['converted']);
        $left = count($report['skipped']) + $report['missing'];

        $response = back()->with('conversion_report', $report);

        if ($converted > 0) {
            $response->with('success', $converted === 1
                ? __('1 account converted.')
                : __(':count accounts converted.', ['count' => $converted]));
        }

        if ($left > 0) {
            $response->with('error', $left === 1
                ? __('1 account was not converted.')
                : __(':count accounts were not converted.', ['count' => $left]));
        }

        return $response;
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private function groupMembershipCounts(Collection $ids): array
    {
        return $this->countBy('group_members', 'user_id', $ids);
    }

    /**
     * Files shared directly with this account. `file_assignments` is
     * polymorphic — a row points at either a client or a group — so the
     * type has to be pinned or group assignments would be counted as if
     * they belonged to a user with the same id.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private function fileAssignmentCounts(Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('file_assignments')
            ->where('assignable_type', User::class)
            ->whereIn('assignable_id', $ids)
            ->selectRaw('assignable_id as owner_id, count(*) as total')
            ->groupBy('assignable_id')
            ->pluck('total', 'owner_id')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    /**
     * How many staff members have this client in their assigned roster.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private function managedByCounts(Collection $ids): array
    {
        return $this->countBy('staff_client_assignments', 'client_id', $ids);
    }

    /**
     * How many clients this staff member manages.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private function managesCounts(Collection $ids): array
    {
        return $this->countBy('staff_client_assignments', 'staff_id', $ids);
    }

    /**
     * One grouped query per concern, for the whole page. A per-row count
     * here would be an N+1 on a screen that paginates 25 at a time.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private function countBy(string $table, string $column, Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table($table)
            ->whereIn($column, $ids)
            ->selectRaw("{$column} as owner_id, count(*) as total")
            ->groupBy($column)
            ->pluck('total', 'owner_id')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        assert($actor instanceof User);

        return $actor;
    }
}
