<?php

declare(strict_types=1);

namespace App\Modules\Identity\Ldap;

use App\Models\User;
use App\Modules\Identity\AuthSource;
use Illuminate\Support\Facades\Cache;

/**
 * The seam the login flow calls: decides whether the directory applies at
 * all, and stamps what it learns onto the local account.
 *
 * Everything that would make a directory call unnecessary or unsafe is
 * settled here, before any network traffic:
 *
 *  - the feature is off, or ext-ldap is missing, or the host/base DN are
 *    blank (LdapSettings::usable());
 *  - the account is staff and was not promoted from the directory. The
 *    directory never creates a staff account and never answers for one
 *    with a password of its own; it answers only for a directory client
 *    that somebody with create_users promoted, and only while the
 *    installation allows that (servesAccount());
 *  - the password is empty or whitespace. Under RFC 4513 a simple bind
 *    with an empty password against a valid DN is an *unauthenticated*
 *    bind and succeeds — the classic LDAP auth bypass. LdapRecord guards
 *    the empty case with `empty()`, which is false for `" "`, so a
 *    whitespace-only password would otherwise reach a real bind;
 *  - the circuit breaker is open. A directory that stops answering would
 *    otherwise hold a worker on every failed client password, turning
 *    "LDAP is down" into "the login page is down".
 */
class LdapAuthenticator
{
    /**
     * Long enough that an outage does not cost every login a timeout,
     * short enough that recovery is not noticeable.
     */
    private const BREAKER_KEY = 'identity.ldap.unreachable';

    private const BREAKER_SECONDS = 60;

    public function __construct(
        private readonly LdapDirectory $directory,
    ) {}

    public function enabled(): bool
    {
        return LdapSettings::current()->usable();
    }

    /**
     * Verify a password against the directory on behalf of an account that
     * already exists locally.
     *
     * $user is null when nobody local matches — provisioning handles that
     * case, and this method still answers so the caller can decide.
     */
    public function attempt(string $email, string $password, ?User $user = null): ?LdapIdentity
    {
        if (! $this->applies($password, $user)) {
            return null;
        }

        $identity = $this->directory->authenticate($email, $password);

        if ($identity === null) {
            return null;
        }

        Cache::forget(self::BREAKER_KEY);

        // A staff account answers only to the directory entry it was
        // promoted from, not to whichever entry holds its address today.
        // The lookup is by address, so without this, anyone who later
        // gets that address onto their own entry gets the staff account,
        // administrator included. A client is matched by address, as
        // it always was.
        if ($user !== null && ! $user->isClient() && ! $this->sameEntry($user->ldap_dn, $identity->dn)) {
            return null;
        }

        return $identity;
    }

    /**
     * Whether two DNs name the same entry. Directories compare DNs without
     * regard to case or to spaces around the separators, so this does too.
     */
    private function sameEntry(?string $stored, string $found): bool
    {
        if ($stored === null || $stored === '') {
            return false;
        }

        $normalise = fn (string $dn): string => strtolower((string) preg_replace('/\s*([,=+])\s*/', '$1', trim($dn)));

        return $normalise($stored) === $normalise($found);
    }

    /**
     * The address a directory username belongs to, so a login typed as a
     * username can carry on exactly as if the address had been typed.
     * Null whenever username sign-in is off or the breaker is open.
     */
    public function emailForUsername(string $username): ?string
    {
        if (! LdapSettings::current()->allowsUsernameSignIn() || $this->breakerOpen()) {
            return null;
        }

        return $this->directory->emailForUsername($username);
    }

    /**
     * Record what the directory told us about an account that already
     * exists, so an administrator can see which entry it corresponds to.
     *
     * `auth_source` is set here only when the account has no source of its
     * own yet — a login is not an authenticated request and has no business
     * flipping a privilege-adjacent flag on an account it did not create.
     */
    public function stamp(User $user, LdapIdentity $identity): void
    {
        $user->forceFill([
            'ldap_dn' => $identity->dn,
            'ldap_synced_at' => now(),
        ])->save();
    }

    public function markUnreachable(): void
    {
        Cache::put(self::BREAKER_KEY, true, self::BREAKER_SECONDS);
    }

    private function applies(string $password, ?User $user): bool
    {
        if (trim($password) === '') {
            return false;
        }

        if ($user !== null && ! $this->servesAccount($user)) {
            return false;
        }

        if ($this->breakerOpen()) {
            return false;
        }

        return $this->enabled();
    }

    private function breakerOpen(): bool
    {
        return Cache::get(self::BREAKER_KEY) === true;
    }

    /**
     * Whether this account's password lives in the directory rather than
     * here — in which case the local hash is not consulted at all.
     */
    public function isDirectoryAccount(?User $user): bool
    {
        return $user !== null
            && $user->auth_source === AuthSource::Ldap
            && $this->servesAccount($user);
    }

    /**
     * Whether the directory may answer for this account at all.
     *
     * Every client, as before. A staff account only when both hold: it
     * carries the directory stamp, which nothing but provisioning and a
     * promotion that kept it ever writes, and the installation has
     * switched `staff_sign_in` on. So a staff account created here, or one
     * given a password at promotion, never reaches the directory even
     * when an entry with its address exists -- the takeover the
     * client-only rule was there to prevent.
     *
     * Read from the stored flag rather than allowsStaffSignIn(): whether
     * the directory is usable right now is applies()'s question. Asking it
     * here would make the local placeholder hash the credential whenever
     * the directory is switched off for a moment.
     */
    public function servesAccount(User $user): bool
    {
        if ($user->isClient()) {
            return true;
        }

        return $user->auth_source === AuthSource::Ldap
            && LdapSettings::current()->staff_sign_in;
    }
}
