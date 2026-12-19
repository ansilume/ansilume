<?php

declare(strict_types=1);

namespace app\services;

use app\models\User;
use yii\db\ActiveQuery;

/**
 * The search of the users list (GET /user/index) and of
 * GET /api/v1/users: `q`, a part of the username or the email address,
 * without case (LIKE, with % and _ taken as themselves), and `auth_source`,
 * local or ldap. A value that is no text (`?q[]=x`), and an auth source
 * that is neither, filter nothing.
 *
 * Up to 2.18.0 neither list could search: the web list's filter box only
 * hid the rows of the page shown (30 users), so with a directory of many
 * users, which each sign-in adds, a user past the first page was not found.
 */
final class UserSearch
{
    /** The longest `q` that is used; a longer one is cut. */
    public const MAX_QUERY = 255;

    private function __construct(public readonly string $q, public readonly ?string $authSource)
    {
    }

    /**
     * The search of a request's query parameters.
     *
     * @param array<array-key, mixed> $params
     */
    public static function fromQueryParams(array $params): self
    {
        $q = $params['q'] ?? '';
        $source = $params['auth_source'] ?? null;
        $sources = [User::AUTH_SOURCE_LOCAL, User::AUTH_SOURCE_LDAP];

        return new self(
            is_string($q) ? mb_substr(trim($q), 0, self::MAX_QUERY) : '',
            is_string($source) && in_array($source, $sources, true) ? $source : null
        );
    }

    /**
     * Whether the search filters anything.
     */
    public function isActive(): bool
    {
        return $this->q !== '' || $this->authSource !== null;
    }

    /**
     * $query of users, narrowed to those the search finds.
     */
    public function apply(ActiveQuery $query): ActiveQuery
    {
        if ($this->q !== '') {
            $query->andWhere(['or', ['like', 'username', $this->q], ['like', 'email', $this->q]]);
        }
        if ($this->authSource !== null) {
            $query->andWhere(['auth_source' => $this->authSource]);
        }
        return $query;
    }
}
