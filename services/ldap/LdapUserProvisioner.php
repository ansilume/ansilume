<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\models\User;
use yii\base\Component;

/**
 * Persists the outcome of an LDAP authentication into the local database.
 *
 * Responsibilities:
 *  - Resolve an {@see LdapAuthResult} to an existing {@see User} (by stable
 *    ldap_uid first, then username for first-touch admin pre-creation).
 *  - Auto-create a local user record on first successful bind, when
 *    {@see LdapConfig::$autoProvision} is true.
 *  - Reconcile RBAC role assignments against the roles returned by the
 *    role-mapping logic, removing roles the directory no longer grants.
 *  - Re-activate an account that ldap/sync deactivated because the
 *    directory no longer had the user ({@see User::$ldap_sync_disabled})
 *    once the directory has the user again. An account deactivated in
 *    Ansilume stays inactive whatever the directory says
 *    ({@see staysInactive()}, CLAUDE.md security rule 15).
 *
 * The provisioner deliberately does NOT touch passwords. LDAP users
 * carry the {@see User::LDAP_PASSWORD_SENTINEL} hash so the local
 * bcrypt path can never match them, regardless of any future bug.
 */
class LdapUserProvisioner extends Component
{
    /** Why no account was saved: no account is the entry's and auto-provisioning is off. */
    public const AUTO_PROVISION_DISABLED = 'Auto-provisioning disabled and no pre-created local user.';

    /**
     * Why no account was saved: the LDAP account of the entry's username
     * names another UID, so it belongs to another directory entry, one that
     * was deleted and created again under the same name
     * ({@see LdapAccountMatch}). Up to 2.18.0 the new entry took that
     * account over, its teams, API tokens, schedules and notification
     * templates included. An administrator who means the account for the
     * new entry clears its LDAP UID (Edit User, or PUT /api/v1/users/{id}
     * with "ldap_uid": "").
     */
    public const UID_CONFLICT = 'The Ansilume account of this username belongs to another directory entry (another LDAP UID).';

    /**
     * Why no account was saved: another account has the entry's username as
     * the database compares usernames (without case or accents, `jurgen`
     * and `jürgen` alike): a local account of that name, or an LDAP account
     * of a name that only the collation holds for the same.
     */
    public const USERNAME_TAKEN = 'The directory username is taken by another Ansilume account (usernames compare without case or accents).';

    /**
     * Why ldap/sync disables an account: the directory's entry of its
     * username has another LDAP UID, so the account's own entry was deleted
     * (and another created under its name).
     */
    public const ENTRY_REPLACED = 'The directory entry of this username has another LDAP UID: the entry of the account was deleted.';

    /** Why no account was saved: the account's rules refused it (sprintf: the attributes). */
    public const SAVE_REFUSED = 'The account could not be saved (%s).';

    private ?string $lastRefusal = null;

    /** @var LdapProvisioningAudit::VIA_* what the audit entries name as their writer */
    private string $via = LdapProvisioningAudit::VIA_SIGN_IN;

    private bool $lastChanged = false;

    /** What reconcileRoles() answers when it changes nothing. */
    private const NO_ROLE_CHANGE = ['added' => [], 'removed' => [], 'unknown' => [], 'final' => []];

    /** What {@see lastChanges()} answers before a save. */
    private const NO_CHANGES = ['attributes' => [], 'roles' => ['added' => [], 'removed' => []]];

    /** @var array{attributes: array<string, array{from: string, to: string}>, roles: array{added: list<string>, removed: list<string>}} */
    private array $lastChanges = self::NO_CHANGES;

    /**
     * This provisioner as ldap/sync uses it: its audit entries name no actor
     * and say `via` sync (LdapProvisioningAudit::VIA_SYNC); a sign-in's name
     * the user.
     */
    public function forSync(): static
    {
        $sync = clone $this;
        $sync->via = LdapProvisioningAudit::VIA_SYNC;
        return $sync;
    }

    /**
     * Why the last {@see provisionOrUpdate()} returned null: one of
     * AUTO_PROVISION_DISABLED, UID_CONFLICT, USERNAME_TAKEN or
     * SAVE_REFUSED; null after one that returned the user.
     */
    public function getLastRefusal(): ?string
    {
        return $this->lastRefusal;
    }

    /**
     * Whether the last {@see provisionOrUpdate()} changed the account: made
     * it, activated it again, changed its email, DN or UID, or added or
     * revoked a role. ldap/sync counts the users it changed as `updated`
     * and the others as `unchanged`.
     */
    public function changedLastAccount(): bool
    {
        return $this->lastChanged;
    }

    /**
     * What the last {@see provisionOrUpdate()} that saved the account
     * changed of its attributes ({from, to}) and roles (added, revoked), as
     * `ldap/sync --dry-run` names them; nothing after one that saved none.
     * ldap/sync lists them: up to the AD campaign's fixes only the dry run
     * did.
     *
     * @return array{attributes: array<string, array{from: string, to: string}>, roles: array{added: list<string>, removed: list<string>}}
     */
    public function lastChanges(): array
    {
        return $this->lastChanges;
    }

    /**
     * Find the existing local User that matches the directory entry, or
     * provision a new one when auto-provisioning is enabled.
     *
     * Returns null when no account is the entry's and auto-provisioning is
     * disabled, when the account of the entry's username belongs to another
     * directory entry, and when the account cannot be saved:
     * {@see getLastRefusal()} says which.
     */
    public function provisionOrUpdate(LdapAuthResult $result, LdapConfig $config): ?User
    {
        $this->lastRefusal = null;
        $this->lastChanged = false;
        $this->lastChanges = self::NO_CHANGES;
        $existing = $this->resolveUser($result);
        $isNew = $existing === null;

        if ($isNew) {
            $refusal = $this->refusalOfNewAccount($result, $config);
            if ($refusal !== null) {
                $this->lastRefusal = $refusal;
                return null;
            }
            $existing = $this->buildNewUser($result);
        }

        /** @var User $user */
        $user = $existing;
        $snapshot = self::snapshotOf($user);

        $reEnabled = $this->applyDirectoryAttributes($user, $result, $snapshot);

        if ($isNew) {
            $user->generateAuthKey();
        }
        if (!$user->save()) {
            $this->lastRefusal = $this->saveRefusal($user);
            if (!$isNew) {
                $this->applyRolesOfUnsavedAccount($user, $result);
            }
            return null;
        }

        $roleChange = $this->roleChangeOf((int)$user->id, $result, $isNew);
        LdapProvisioningAudit::fromApp($this->via)->accountSaved($user, $result, $this->auditedChanges($user, $result, $snapshot), $roleChange, $isNew, $reEnabled);
        $this->recordChanges($this->attributeChanges($user, $result, $snapshot), $roleChange, $isNew || $reEnabled);

        return $user;
    }

    /**
     * Keep what the save changed ({@see lastChanges()}, {@see changedLastAccount()}).
     *
     * @param array<string, array{from: string, to: string}> $attributes
     * @param array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>} $roleChange
     * @param bool $madeOrActivated whether the save made the account or activated it again
     */
    private function recordChanges(array $attributes, array $roleChange, bool $madeOrActivated): void
    {
        $this->lastChanges = ['attributes' => $attributes, 'roles' => ['added' => $roleChange['added'], 'removed' => $roleChange['removed']]];
        $this->lastChanged = $madeOrActivated || $roleChange['added'] !== [] || $roleChange['removed'] !== [] || $attributes !== [];
    }

    /**
     * What provisionOrUpdate() compares the account with after it applied
     * the directory's attributes.
     *
     * @return array{status: int, dn: string, email: string, uid: string, username: string, email_refused: string|null, username_refused: string|null}
     */
    private static function snapshotOf(User $user): array
    {
        return [
            'status' => (int)$user->status,
            'dn' => (string)($user->ldap_dn ?? ''),
            'email' => (string)$user->email,
            'uid' => (string)($user->ldap_uid ?? ''),
            'username' => (string)$user->username,
            'email_refused' => null,
            'username_refused' => null,
        ];
    }

    /**
     * The roles of an existing account whose save Ansilume refused
     * (SAVE_REFUSED): the account is the entry's, so its roles follow the
     * directory all the same, a role of a group the user left is revoked
     * (audited in ldap.user.roles_changed with `save_refused`). Up to 2.18.0
     * a refused save skipped the roles, and a user removed from a mapped
     * group kept the role, with their sessions and API tokens.
     */
    private function applyRolesOfUnsavedAccount(User $user, LdapAuthResult $result): void
    {
        $roleChange = $this->roleChangeOf((int)$user->id, $result, false);
        LdapProvisioningAudit::fromApp($this->via)->rolesOfUnsavedAccount($user, $result, $roleChange, (string)$this->lastRefusal);
    }

    /**
     * The roles a sign-in or ldap/sync sets. Without LDAP_ROLE_MAPPING the
     * directory manages no roles: a new account gets LDAP_DEFAULT_ROLE, an
     * existing one keeps the roles an admin gave it (up to 2.18.0 every
     * sign-in revoked them).
     *
     * @return array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>}
     */
    private function roleChangeOf(int $userId, LdapAuthResult $result, bool $isNew): array
    {
        return $isNew || $result->rolesManaged ? $this->reconcileRoles($userId, $result->roles) : self::NO_ROLE_CHANGE;
    }

    /**
     * What {@see provisionOrUpdate()} would change of the existing $user for
     * $result, without changing anything: the attributes as {from, to}, the
     * roles it would add and revoke and the mapped names that are no role,
     * and why the save would be refused (`error`, SAVE_REFUSED or
     * USERNAME_TAKEN; null when it would be saved). For
     * `ldap/sync --dry-run`, which up to 2.18.0 reported a clean run that the
     * sync then failed.
     *
     * @return array{attributes: array<string, array{from: string, to: string}>, roles: array{added: list<string>, removed: list<string>, unknown: list<string>}, error: string|null}
     */
    public function preview(User $user, LdapAuthResult $result): array
    {
        $copy = clone $user;
        $snapshot = self::snapshotOf($copy);
        $this->applyDirectoryAttributes($copy, $result, $snapshot);
        $error = $copy->validate() ? null : $this->saveRefusal($copy);
        $auth = \Yii::$app->authManager;
        $roles = $result->rolesManaged && $auth !== null
            ? (new LdapRoleAssignments($auth))->plan((int)$user->id, $result->roles)
            : ['added' => [], 'removed' => [], 'unknown' => []];
        return ['attributes' => $this->attributeChanges($copy, $result, $snapshot), 'roles' => $roles, 'error' => $error];
    }

    /**
     * Why no new account may be made for the entry of $result, or null: the
     * account of its username belongs to another directory entry (audited
     * as ldap.user.uid_mismatch), or auto-provisioning is off.
     */
    private function refusalOfNewAccount(LdapAuthResult $result, LdapConfig $config): ?string
    {
        $named = LdapAccountMatch::ldapAccountNamed($result);
        if ($named !== null) {
            LdapProvisioningAudit::fromApp($this->via)->uidMismatch($named, $result);
            return self::UID_CONFLICT;
        }
        return $config->autoProvision ? null : self::AUTO_PROVISION_DISABLED;
    }

    /**
     * Why the save of $user failed, without the values of its attributes.
     */
    private function saveRefusal(User $user): string
    {
        if ($user->hasErrors('username') && User::find()->where(['username' => $user->username])->exists()) {
            return self::USERNAME_TAKEN;
        }
        return sprintf(self::SAVE_REFUSED, implode(', ', array_keys($user->getErrors())));
    }

    /**
     * Pin auth_source/sentinel and copy directory attributes onto the user.
     * Returns true if the user transitioned from inactive to active. A
     * directory address the account cannot have is left out
     * ({@see LdapEmailChoice}), and why goes into $snapshot['email_refused'];
     * a directory username another account has, likewise
     * ($snapshot['username_refused']).
     *
     * @param array{status: int, dn: string, email: string, uid: string, username: string, email_refused: ?string, username_refused: ?string} $snapshot
     */
    private function applyDirectoryAttributes(User $user, LdapAuthResult $result, array &$snapshot): bool
    {
        // Always pin auth_source + sentinel — defends against database
        // tampering by an admin (or a buggy migration) that would
        // otherwise turn an LDAP account into a passwordless local one.
        $user->markAsLdapManaged();
        $user->ldap_uid = $result->uid;
        $user->ldap_dn = $result->dn;
        if (!$user->isNewRecord) {
            $this->applyDirectoryNames($user, $result, $snapshot);
        }
        $user->last_synced_at = time();
        $previousStatus = $snapshot['status'];

        // Re-enable an account that ldap/sync deactivated because the
        // directory no longer had the user: the directory has them again. An
        // account deactivated in Ansilume stays inactive (staysInactive()).
        if ($previousStatus === User::STATUS_ACTIVE || $this->staysInactive($user)) {
            return false;
        }
        $user->status = User::STATUS_ACTIVE;
        $user->ldap_sync_disabled = false;
        return true;
    }

    /**
     * The username and the email address of the directory, for an existing
     * account: a user renamed in the directory (sAMAccountName, after a
     * marriage) keeps their account, found by its UID, under the new name.
     * Up to 2.18.0 the account kept the old name, and every ldap/sync, which
     * looked accounts up by it, disabled the account and deleted its API
     * tokens until the user signed in again. A name or an address another
     * account has is left out, with why in $snapshot.
     *
     * @param array{status: int, dn: string, email: string, uid: string, username: string, email_refused: ?string, username_refused: ?string} $snapshot
     */
    private function applyDirectoryNames(User $user, LdapAuthResult $result, array &$snapshot): void
    {
        if ($result->username !== '' && $result->username !== $snapshot['username']) {
            $taken = User::find()->where(['username' => $result->username])->andWhere(['!=', 'id', (int)$user->id])->exists();
            $snapshot['username_refused'] = $taken ? self::USERNAME_TAKEN : null;
            if (!$taken) {
                $user->username = $result->username;
            }
        }
        if ($result->email !== '' && $result->email !== $snapshot['email']) {
            $snapshot['email_refused'] = LdapEmailChoice::refusalOf($result->email, (int)$user->id);
            if ($snapshot['email_refused'] === null) {
                $user->email = $result->email;
            }
        }
    }

    /**
     * Whether the directory leaves $user inactive: an inactive account that
     * ldap/sync did not deactivate (no {@see User::$ldap_sync_disabled}), so
     * one deactivated in Ansilume (the status toggle, the Edit User form,
     * PUT /api/v1/users/{id}) or by anything else. provisionOrUpdate() keeps
     * such an account inactive, an LDAP sign-in refuses it and ldap/sync
     * leaves it inactive; only a change of its status in Ansilume activates
     * it. False for an active account and for one ldap/sync deactivated.
     */
    public function staysInactive(User $user): bool
    {
        return (int)$user->status !== User::STATUS_ACTIVE && !$user->ldap_sync_disabled;
    }

    /**
     * What ldap.user.synced records of the attributes: the changes, and why
     * the directory's address or username was left out (`email_refused`,
     * `username_refused`).
     *
     * @param array{status: int, dn: string, email: string, uid: string, username: string, email_refused: ?string, username_refused: ?string} $snapshot
     * @return array<string, mixed>
     */
    private function auditedChanges(User $user, LdapAuthResult $result, array $snapshot): array
    {
        $changes = $this->attributeChanges($user, $result, $snapshot);
        foreach (['email_refused', 'username_refused'] as $refused) {
            if ($snapshot[$refused] !== null) {
                $changes[$refused] = $snapshot[$refused];
            }
        }
        return $changes;
    }

    /**
     * The email address, username, DN and UID that changed since $snapshot,
     * each as {from, to}.
     *
     * @param array{status: int, dn: string, email: string, uid: string, username: string, email_refused: ?string, username_refused: ?string} $snapshot
     * @return array<string, array{from: string, to: string}>
     */
    private function attributeChanges(User $user, LdapAuthResult $result, array $snapshot): array
    {
        $changed = [];
        $now = ['email' => (string)$user->email, 'username' => (string)$user->username, 'dn' => $result->dn, 'uid' => $result->uid];
        foreach ($now as $field => $value) {
            if ($snapshot[$field] !== $value) {
                $changed[$field] = ['from' => $snapshot[$field], 'to' => $value];
            }
        }
        return $changed;
    }

    /**
     * Resolve the local User for an LDAP result. Looks up by stable
     * `ldap_uid` first, then by username to claim a pre-created account
     * ({@see LdapAccountMatch}).
     *
     * The username path only matches accounts that are already marked
     * `auth_source=ldap` — we never silently convert a local account
     * into an LDAP one (that would let a directory user hijack a local
     * username collision) — whose username is the entry's but for its
     * case, and that name no other UID: an account of another directory
     * entry is never resolved (provisionOrUpdate() refuses it with
     * UID_CONFLICT).
     */
    public function resolveUser(LdapAuthResult $result): ?User
    {
        $byUid = $result->uid !== '' ? LdapAccountMatch::accountOfUid($result->uid) : null;
        if ($byUid !== null) {
            return $byUid;
        }
        $byName = LdapAccountMatch::ldapAccountNamed($result);
        return $byName !== null && LdapAccountMatch::isClaimable($byName, $result) ? $byName : null;
    }

    /**
     * Build (but do not save) a fresh User row populated from the LDAP
     * result. Status is ACTIVE; the password column carries the sentinel.
     */
    private function buildNewUser(LdapAuthResult $result): User
    {
        $user = new User();
        $user->username = $result->username;
        $user->email = LdapEmailChoice::forNewAccount($result);
        $user->status = User::STATUS_ACTIVE;
        $user->is_superadmin = false;
        return $user;
    }

    /**
     * Replace the user's role assignments with exactly $targetRoles
     * ({@see LdapRoleAssignments::apply()}): names compare as the role table
     * compares them, the stored name counts, and a name that is no role is
     * skipped, logged and returned as `unknown`.
     *
     * Returns the diff and the roles the user holds afterwards (`final`),
     * so the caller can audit it.
     *
     * @param list<string> $targetRoles
     * @return array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>}
     */
    public function reconcileRoles(int $userId, array $targetRoles): array
    {
        $auth = \Yii::$app->authManager;
        if ($auth === null) {
            return self::NO_ROLE_CHANGE;
        }
        return (new LdapRoleAssignments($auth))->apply($userId, array_values(array_unique($targetRoles)));
    }

    /**
     * Mark a user as inactive after a sync confirms the directory no
     * longer recognises them, with {@see User::$ldap_sync_disabled} set in
     * the same save, so that the directory activates the account again
     * once it has the user again. Rotates auth_key (kills active sessions)
     * and deletes API tokens (kills programmatic access). Audited.
     *
     * Returns true if the user was disabled, false if the user was
     * already inactive (idempotent).
     */
    public function disableMissingUser(User $user, string $reason): bool
    {
        if ((int)$user->status === User::STATUS_INACTIVE) {
            return false;
        }
        $user->status = User::STATUS_INACTIVE;
        $user->ldap_sync_disabled = true;
        // Rotate auth_key so any browser session cookie tied to the
        // old key becomes invalid immediately on next request.
        $user->generateAuthKey();
        $user->last_synced_at = time();
        $user->save();

        // Revoke API tokens — programmatic access must die when the
        // directory revokes the user's identity.
        \app\models\ApiToken::deleteAll(['user_id' => $user->id]);

        // Strip RBAC assignments so any cached permission table
        // doesn't continue granting access.
        $auth = \Yii::$app->authManager;
        $auth?->revokeAll((int)$user->id);

        // Only ldap/sync disables an account: its entry names no actor.
        LdapProvisioningAudit::fromApp(LdapProvisioningAudit::VIA_SYNC)->disabled($user, $reason);
        return true;
    }
}
