<?php

declare(strict_types=1);

namespace App\Modules\Identity;

/**
 * Where an account's credentials actually live.
 *
 * A string rather than an `is_ldap` boolean: a third source (SAML/OIDC) is
 * a stated goal for this product, not a hypothetical, and a boolean would
 * have to be replaced rather than extended.
 *
 * For a client this is provenance and display. For a staff account the
 * `ldap` value is more than that: together with the installation's
 * `staff_sign_in` setting it is what lets the directory answer for the
 * account (LdapAuthenticator::servesAccount()). It is not mass-assignable,
 * and only three things write it: provisioning, which makes clients only;
 * a promotion that keeps the directory sign-in; and the paths that set a
 * local password, which move it back to `local`.
 */
enum AuthSource: string
{
    /** A password stored in this installation. */
    case Local = 'local';

    /** Created by, and verified against, an LDAP directory. */
    case Ldap = 'ldap';

    /**
     * Created by an OAuth2 / OpenID Connect provider on first sign-in.
     *
     * Unlike Ldap this does not mean "the password lives elsewhere and
     * the local hash is never consulted" — a social account may later set
     * a real password, and a *local* account may link a provider without
     * ever becoming this. It means the account came into existence
     * without anybody choosing a password for it, which is what
     * AccountConversion::requiresNewPassword() acts on.
     */
    case Social = 'social';
}
