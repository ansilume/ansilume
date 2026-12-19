<?php

declare(strict_types=1);

namespace app\components;

use app\models\ApiToken;
use app\models\User;
use yii\base\Behavior;
use yii\db\BaseActiveRecord;

/**
 * Deactivating a user ends their access for good: every save that takes the
 * status of a {@see User} from active to another status gives the account a
 * new auth_key, which ends its sessions and remember-me cookies, and deletes
 * its API tokens. Activating the account again brings neither back.
 *
 * Up to 2.18.0 the status toggle, the Edit User form and
 * PUT /api/v1/users/{id} only changed the status: while the account was
 * inactive every request was refused, but once an admin activated it again
 * (after a password reset of a compromised account, say), its old session,
 * a copied remember-me cookie and every API token worked again. ldap/sync
 * did revoke them (LdapUserProvisioner::disableMissingUser()); every other
 * path does now too.
 *
 * The key and the tokens go before the status is written: the new key is
 * saved on its own and the tokens deleted, then the update writes the
 * status. A failure of either leaves the account active and the save
 * failed; a failure of the status update leaves an active account without
 * its old sessions and tokens. Never an inactive account that keeps them,
 * which activating it again would bring back: up to the review of the AD
 * campaign the tokens were deleted after the status was saved, without a
 * transaction, so a failure there kept them. A save limited to some
 * attributes, such as save(false, ['status']), revokes the same. Only
 * ActiveRecord saves raise the events: a bulk User::updateAll() of the
 * status revokes nothing.
 */
class DeactivationRevokesAccessBehavior extends Behavior
{
    /** The API tokens the last save of the owner deleted, or null when it deactivated nothing. */
    public ?int $revokedTokens = null;

    /** @return array<string, string> */
    public function events(): array
    {
        return [
            BaseActiveRecord::EVENT_BEFORE_UPDATE => 'revokeOnDeactivation',
        ];
    }

    /**
     * Before an update that deactivates the account, and before it writes
     * the status: a new auth_key, saved on its own, and its API tokens
     * deleted.
     */
    public function revokeOnDeactivation(): void
    {
        $this->revokedTokens = null;
        $user = $this->user();
        if (!$this->deactivates((int)$user->getOldAttribute('status'), (int)$user->status)) {
            return;
        }
        $user->generateAuthKey();
        $user->updateAttributes(['auth_key']);
        $this->revokedTokens = ApiToken::deleteAll(['user_id' => (int)$user->id]);
    }

    /**
     * The tokens the last save of $user deleted (`tokens_revoked` of its
     * audit entry), or [] when it deactivated nothing.
     *
     * @return array{tokens_revoked?: int}
     */
    public static function auditOf(User $user): array
    {
        $behavior = $user->getBehavior('deactivationRevokesAccess');
        if (!$behavior instanceof self || $behavior->revokedTokens === null) {
            return [];
        }
        return ['tokens_revoked' => $behavior->revokedTokens];
    }

    private function deactivates(int $from, int $to): bool
    {
        return $from === User::STATUS_ACTIVE && $to !== User::STATUS_ACTIVE;
    }

    private function user(): User
    {
        /** @var User $owner attached to User only */
        $owner = $this->owner;

        return $owner;
    }
}
