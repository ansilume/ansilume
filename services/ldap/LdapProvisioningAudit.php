<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\models\AuditLog;
use app\models\User;
use app\services\AuditService;

/**
 * The audit entries of {@see LdapUserProvisioner}: what a sign-in or
 * ldap/sync made of an account (`ldap.user.provisioned`, `ldap.user.synced`,
 * `ldap.user.reenabled`, `ldap.user.roles_changed`), why it refused one
 * (`ldap.user.uid_mismatch`) and why it disabled one (`ldap.user.disabled`).
 * Nothing is written while the application has no audit service.
 *
 * Each entry names what wrote it (`via`): VIA_SIGN_IN, the user's own
 * sign-in, whose entries name the user as the actor; VIA_SYNC, ldap/sync,
 * whose entries name no actor (the system, as notification.* entries do).
 * Up to 2.18.0 every entry named the account it was about as its actor, so
 * the audit log showed an account that ldap/sync had disabled as having
 * disabled itself.
 */
final class LdapProvisioningAudit
{
    /** `via` of an entry a sign-in wrote; its actor is the user. */
    public const VIA_SIGN_IN = 'sign-in';

    /** `via` of an entry ldap/sync wrote; it names no actor. */
    public const VIA_SYNC = 'sync';

    /**
     * `no_mapped_group` of ldap.user.roles_changed: a sign-in or ldap/sync
     * revoked roles of a user in whose groups the group search found no group
     * of LDAP_ROLE_MAPPING. The roles follow the directory, so this is what
     * a user who left every mapped group looks like; it is also what a
     * group filter that matches nothing and a mapped group moved or renamed
     * in the directory (its DN key then names no group) look like, which
     * up to the AD campaign's fixes left only `removed` in the entry.
     */
    public const NO_MAPPED_GROUP = 'The group search found no group of LDAP_ROLE_MAPPING for the user: the roles held through the directory were revoked. If the user is still in a mapped group, check LDAP_GROUP_FILTER, LDAP_GROUP_BASE_DN and the keys of LDAP_ROLE_MAPPING with ldap/test-connection (a group moved or renamed in the directory has another DN).';

    /** The names of the user's groups NO_MAPPED_GROUP's entry lists at most. */
    public const GROUPS_LISTED = 20;

    /** Logged (warning) with NO_MAPPED_GROUP (sprintf: the username, the roles revoked). */
    public const NO_MAPPED_GROUP_LOG = 'LDAP user "%s" is in no group of LDAP_ROLE_MAPPING: revoked %s.';

    /**
     * @param self::VIA_* $via
     */
    public function __construct(private readonly ?AuditService $audit, private readonly string $via = self::VIA_SIGN_IN)
    {
    }

    /**
     * @param self::VIA_* $via
     */
    public static function fromApp(string $via = self::VIA_SIGN_IN): self
    {
        if (!\Yii::$app->has('auditService')) {
            return new self(null, $via);
        }
        /** @var AuditService $svc */
        $svc = \Yii::$app->get('auditService');
        return new self($svc, $via);
    }

    /**
     * The entries of an account a sign-in or ldap/sync saved: provisioned
     * (a new one) or synced (what changed of an existing one: $changes, the
     * attributes as {from, to} and why one was left out), re-enabled, and
     * the roles it added or revoked.
     *
     * @param array<string, mixed> $changes
     * @param array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>} $roleChange
     */
    public function accountSaved(User $user, LdapAuthResult $result, array $changes, array $roleChange, bool $isNew, bool $reEnabled): void
    {
        if ($this->audit === null) {
            return;
        }
        if ($isNew) {
            $this->provisioned($user, $result, $roleChange);
        } elseif ($changes !== [] || $roleChange['added'] !== [] || $roleChange['removed'] !== []) {
            $this->log(AuditLog::ACTION_LDAP_USER_SYNCED, $user, array_merge($changes, [
                'roles_added' => $roleChange['added'],
                'roles_removed' => $roleChange['removed'],
            ]));
        }
        if ($reEnabled) {
            $this->log(AuditLog::ACTION_LDAP_USER_REENABLED, $user, ['username' => $user->username, 'dn' => $result->dn]);
        }
        $this->rolesChanged($user, $roleChange, $this->noMappedGroup($user, $result, $roleChange));
    }

    /**
     * The roles a sign-in or ldap/sync changed of an account whose save was
     * refused ($refusal: LdapUserProvisioner::SAVE_REFUSED, USERNAME_TAKEN).
     *
     * @param array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>} $roleChange
     */
    public function rolesOfUnsavedAccount(User $user, LdapAuthResult $result, array $roleChange, string $refusal): void
    {
        $this->rolesChanged($user, $roleChange, ['save_refused' => $refusal] + $this->noMappedGroup($user, $result, $roleChange));
    }

    /**
     * `no_mapped_group` (NO_MAPPED_GROUP), how many groups the group search
     * found (`groups_found`) and the names of the first GROUPS_LISTED of them
     * (`groups`), when the roles of $result come from no
     * mapped group and $roleChange revokes one; logged as a warning too.
     *
     * @param array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>} $roleChange
     * @return array<string, mixed>
     */
    private function noMappedGroup(User $user, LdapAuthResult $result, array $roleChange): array
    {
        if ($result->inMappedGroup || !$result->rolesManaged || $roleChange['removed'] === []) {
            return [];
        }
        \Yii::warning(sprintf(self::NO_MAPPED_GROUP_LOG, (string)$user->username, implode(', ', $roleChange['removed'])), 'ldap');
        return [
            'no_mapped_group' => self::NO_MAPPED_GROUP,
            'groups_found' => count($result->groups),
            'groups' => array_slice($result->groups, 0, self::GROUPS_LISTED),
        ];
    }

    /**
     * A directory entry of another UID than the account $named signed in
     * with its name (ldap.user.uid_mismatch).
     */
    public function uidMismatch(User $named, LdapAuthResult $result): void
    {
        $this->audit?->log(AuditLog::ACTION_LDAP_UID_MISMATCH, 'user', (int)$named->id, null, [
            'username' => $result->username,
            'stored_uid' => (string)$named->ldap_uid,
            'directory_uid' => $result->uid,
            'dn' => $result->dn,
            'via' => $this->via,
        ]);
    }

    /**
     * ldap/sync disabled the account for $reason (ldap.user.disabled).
     */
    public function disabled(User $user, string $reason): void
    {
        $this->log(AuditLog::ACTION_LDAP_USER_DISABLED, $user, [
            'username' => $user->username,
            'dn' => $user->ldap_dn,
            'reason' => $reason,
        ]);
    }

    /**
     * @param array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>} $roleChange
     */
    private function provisioned(User $user, LdapAuthResult $result, array $roleChange): void
    {
        $this->log(AuditLog::ACTION_LDAP_USER_PROVISIONED, $user, $this->withUnknown([
            'username' => $user->username,
            'dn' => $result->dn,
            'uid' => $result->uid,
            'email' => $user->email,
            'display_name' => $result->displayName,
            'groups' => $result->groups,
            'roles' => $roleChange['final'],
        ], $roleChange));
    }

    /**
     * The ldap.user.roles_changed entry, when a role was added or revoked.
     *
     * @param array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>} $roleChange
     * @param array<string, mixed> $extra
     */
    private function rolesChanged(User $user, array $roleChange, array $extra): void
    {
        if ($roleChange['added'] === [] && $roleChange['removed'] === []) {
            return;
        }
        $this->log(AuditLog::ACTION_LDAP_ROLES_CHANGED, $user, $this->withUnknown([
            'added' => $roleChange['added'],
            'removed' => $roleChange['removed'],
            'final' => $roleChange['final'],
        ] + $extra, $roleChange));
    }

    /**
     * $entry with `unknown_roles`, the mapped names that are no role, when
     * there are any.
     *
     * @param array<string, mixed> $entry
     * @param array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>} $roleChange
     * @return array<string, mixed>
     */
    private function withUnknown(array $entry, array $roleChange): array
    {
        if ($roleChange['unknown'] !== []) {
            $entry['unknown_roles'] = $roleChange['unknown'];
        }
        return $entry;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function log(string $action, User $user, array $metadata): void
    {
        $actor = $this->via === self::VIA_SIGN_IN ? (int)$user->id : null;
        $this->audit?->log($action, 'user', (int)$user->id, $actor, $metadata + ['via' => $this->via]);
    }
}
