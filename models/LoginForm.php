<?php

declare(strict_types=1);

namespace app\models;

use app\services\LoginRateLimiter;
use app\services\ldap\LdapAccountMatch;
use app\services\ldap\LdapAuthResult;
use app\services\ldap\LdapService;
use app\services\ldap\LdapUserProvisioner;
use yii\base\Model;

class LoginForm extends Model
{
    /**
     * The one error of every refused sign-in, whatever the reason: the form
     * never tells whether the username exists locally, exists in the
     * directory, or is inactive.
     */
    public const INCORRECT_CREDENTIALS = 'Incorrect username or password.';

    /**
     * The reason ldap.login.failed records when the directory accepts the
     * password of an LDAP account that was deactivated in Ansilume
     * (LdapUserProvisioner::staysInactive()): the sign-in is refused and the
     * account is left as it is (CLAUDE.md security rule 15).
     */
    public const DEACTIVATED_IN_ANSILUME = 'Account deactivated in Ansilume.';

    /**
     * The longest username the form takes. Up to 2.18.0 it took any length:
     * a username padded with 66000 spaces signed in (MariaDB compares
     * usernames without trailing spaces, Active Directory ignores them) and
     * its audit entries were too long to be written. The username is
     * trimmed as well.
     */
    public const USERNAME_MAX_LENGTH = 255;

    /**
     * What user.login.throttled records as `throttled` when the directory
     * account's counter refused the sign-in: its other names (the user
     * principal name, the sAMAccountName) used up the limit. A sign-in
     * refused by the counter of its username or address records none.
     */
    public const THROTTLED_ACCOUNT = 'directory account';

    /**
     * The error of a username with a control character (C0, DEL or C1),
     * refused before any account is looked up or any filter is built: up to
     * the AD campaign `jdoe<NUL>a`, `jdoe<NUL>b` … each took a throttle of
     * their own, and Samba cut the name at the NUL and bound as `jdoe`, so
     * the throttle no longer stopped a lockout. Audited as user.login.failed.
     */
    public const USERNAME_CONTROL_CHARACTER = 'Username must not contain control characters.';

    public string $username = '';
    public string $password = '';
    public bool $rememberMe = true;

    private ?User $_user = null;

    /**
     * The credentials the last successful validateCredentials() checked
     * (a hash), so that login() does not check them again: up to 2.18.0 a
     * sign-in bound as the user twice.
     */
    private ?string $validatedFor = null;

    /**
     * The directory account (its UID, else its DN) whose throttle the last
     * directory sign-in counted against, so that a success clears it.
     */
    private ?string $directoryAccount = null;

    /**
     * The username as typed, before the rules trimmed it
     * ({@see beforeValidate()}): an account saved with blanks around its
     * name up to 2.18.0 is found by it ({@see getNamedAccount()}).
     */
    private ?string $typedUsername = null;

    public function rules(): array
    {
        return [
            [['username'], 'trim'],
            [['username', 'password'], 'required'],
            [['username'], 'string', 'max' => self::USERNAME_MAX_LENGTH],
            [['username'], 'validateUsernameCharacters'],
            [['rememberMe'], 'boolean'],
            [['password'], 'validatePassword'],
        ];
    }

    public function beforeValidate(): bool
    {
        $this->typedUsername = $this->username;
        return parent::beforeValidate();
    }

    public function attributeLabels(): array
    {
        return [
            'username' => 'Username',
            'password' => 'Password',
            'rememberMe' => 'Remember me',
        ];
    }

    /**
     * Refuse a username with a control character: C0 (NUL to US), DEL, or
     * C1 (U+0080 to U+009F, in UTF-8 \xC2\x80 to \xC2\x9F), checked byte by
     * byte, so that a username that is no valid UTF-8 is checked too.
     */
    public function validateUsernameCharacters(string $attribute): void
    {
        if (preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', $this->username) === 1) {
            $this->addError($attribute, self::USERNAME_CONTROL_CHARACTER);
        }
    }

    /**
     * Verify the submitted credentials.
     *
     * Routing rules:
     *  - If a local active user with this username exists and is marked
     *    auth_source=local, use the existing bcrypt path.
     *  - If the local user exists and is marked auth_source=ldap, route
     *    to LDAP — the local password column carries the sentinel and
     *    can never match.
     *  - If no local user exists but LDAP is enabled, try LDAP and
     *    auto-provision on success (when the directory configuration
     *    allows it).
     *  - An inactive local user is refused, also while LDAP is enabled
     *    (getUser() resolves inactive users then).
     *
     * The same generic error (INCORRECT_CREDENTIALS) is used for every
     * failure mode so the form does not leak whether the username exists
     * locally, exists in LDAP, is inactive, or is rejected by the
     * directory, and a password is checked with bcrypt for every username
     * ({@see equalizeTiming()}) and, while LDAP is enabled, a refused local
     * sign-in searches the directory as a directory sign-in does
     * ({@see equalizeDirectoryTiming()}), so its time tells little either: a
     * name the directory has still takes the time of a refused bind on
     * top.
     *
     * Before any check, the sign-in takes a slot of the throttle of failed
     * sign-ins ({@see LoginRateLimiter}; the name of a local account counts
     * per client address), and a directory sign-in a slot of
     * its directory account's after the user search, before the bind
     * ({@see authenticateViaDirectory()}); a throttled sign-in gets the same
     * error without any check (or bind) and is audited as
     * user.login.throttled.
     */
    public function validatePassword(string $attribute): void
    {
        if ($this->hasErrors()) {
            return;
        }
        $this->directoryAccount = null;
        $limiter = $this->rateLimiter();
        if ($limiter !== null && !$limiter->attempt($this->username, $this->clientIp(), $this->namesLocalAccount())) {
            $this->audit(AuditLog::ACTION_USER_LOGIN_THROTTLED, $this->getNamedAccount()?->id, []);
            $this->addError($attribute, self::INCORRECT_CREDENTIALS);
            return;
        }
        if (!$this->credentialsAreValid()) {
            $this->addError($attribute, self::INCORRECT_CREDENTIALS);
            return;
        }
        $limiter?->succeeded($this->username, $this->clientIp(), $this->directoryAccount);
    }

    /**
     * Whether the typed username names a local account, whose attempts the
     * throttle counts per client address ({@see LoginRateLimiter}): no
     * directory's lockout depends on them, and whoever knew the name of the
     * only superadmin kept its sign-in refused from anywhere.
     */
    private function namesLocalAccount(): bool
    {
        return $this->getNamedAccount()?->isLocal() === true;
    }

    private function credentialsAreValid(): bool
    {
        $user = $this->getUser();

        // Local user: direct bcrypt validation. validatePassword() on the
        // model already returns false for LDAP users (defense-in-depth),
        // so the next branch handles LDAP-marked accounts.
        if ($user !== null && $user->isLocal()) {
            // Regression: while LDAP was enabled, an inactive local user's
            // right password passed, as getUser() resolves inactive users
            // then; the session died on the next request.
            $valid = $user->validatePassword($this->password) && $user->isActive();
            if (!$valid) {
                $this->equalizeDirectoryTiming();
            }
            return $valid;
        }

        // LDAP path — either the local row says auth_source=ldap, OR there
        // is no local row at all and we may auto-provision one.
        $this->equalizeTiming();
        return $this->validateViaLdap();
    }

    /**
     * Check the password against a bcrypt hash of the cost local passwords
     * have, for a username that has no local account. Up to 2.18.0 a wrong
     * password of a local account took the time of bcrypt (about 0.3 s)
     * and that of any other username a few milliseconds, which told the
     * names of the local break-glass accounts. The hash is made once per
     * cost and kept in the cache.
     */
    private function equalizeTiming(): void
    {
        $security = \Yii::$app->security;
        $cost = $security->passwordHashCost;
        /** @var \yii\caching\CacheInterface $cache */
        $cache = \Yii::$app->cache;
        $hash = $cache->getOrSet(
            self::class . ':dummy-hash:' . $cost,
            static fn (): string => $security->generatePasswordHash($security->generateRandomString(32), $cost),
        );
        if (is_string($hash) && $this->password !== '') {
            $security->validatePassword($this->password, $hash);
        }
    }

    /**
     * While LDAP is enabled, the service bind and the user search of a
     * directory sign-in ({@see LdapService::lookup()}, without a bind as
     * the user), for a refused sign-in of a local account: it
     * answered about 20 ms faster than the name of anyone else, whose
     * sign-in asks the directory, and so told the names of the local
     * (break-glass) accounts apart (review of the AD campaign). The right
     * password of a local account signs in without the directory, also
     * while it does not answer.
     */
    private function equalizeDirectoryTiming(): void
    {
        $ldap = $this->ldapService();
        if ($ldap !== null && $ldap->isEnabled()) {
            $ldap->lookup($this->username);
        }
    }

    /**
     * Try to validate the credentials against the LDAP service and
     * provision/update a local user record on success. Returns false on any
     * failure mode — the caller is responsible for adding the generic error.
     *
     * An account deactivated in Ansilume stays inactive whatever the
     * directory says: when the directory accepts the password of such an
     * account (LdapUserProvisioner::staysInactive()), the sign-in is refused,
     * nothing is written to the account, and ldap.login.failed records
     * DEACTIVATED_IN_ANSILUME. Only an account that ldap/sync deactivated is
     * activated again. A user the provisioner returns inactive, deactivated
     * in Ansilume between the check and the save, is refused too.
     */
    private function validateViaLdap(): bool
    {
        $ldap = $this->ldapService();
        if ($ldap === null || !$ldap->isEnabled()) {
            return false;
        }
        $result = $this->authenticateViaDirectory($ldap);
        if ($result === null) {
            return false;
        }
        $provisioner = $this->ldapProvisioner();
        if ($provisioner === null) {
            return false;
        }
        $existing = $provisioner->resolveUser($result);
        if ($existing !== null && $provisioner->staysInactive($existing)) {
            $this->logLdapFailure(self::DEACTIVATED_IN_ANSILUME, $existing->id);
            return false;
        }
        $persisted = $provisioner->provisionOrUpdate($result, $ldap->getConfig());
        if ($persisted === null) {
            $this->logNotSaved($provisioner, $result, $existing);
            return false;
        }
        if (!$persisted->isActive()) {
            $this->logLdapFailure(self::DEACTIVATED_IN_ANSILUME, $persisted->id);
            return false;
        }

        $this->_user = $persisted;
        return true;
    }

    /**
     * Ask the directory, with the throttle of the directory account between
     * the user search and the bind ({@see LoginRateLimiter::attemptAccount()}):
     * a refusal of the throttle is audited as user.login.throttled, every
     * other one as ldap.login.failed.
     */
    private function authenticateViaDirectory(LdapService $ldap): ?LdapAuthResult
    {
        $limiter = $this->rateLimiter();
        $mayBindAs = $limiter === null ? null : function (string $account) use ($limiter): bool {
            $this->directoryAccount = $account;
            return $limiter->attemptAccount($account);
        };
        $result = $ldap->authenticate($this->username, $this->password, $mayBindAs);
        if ($result !== null) {
            return $result;
        }
        $accountId = $this->getNamedAccount()?->id;
        if ($ldap->getLastError() === LdapService::ACCOUNT_THROTTLED) {
            $this->audit(AuditLog::ACTION_USER_LOGIN_THROTTLED, $accountId, ['throttled' => self::THROTTLED_ACCOUNT]);
        } else {
            $this->logLdapFailure($ldap->getLastError(), $accountId);
        }
        return null;
    }

    /**
     * The directory accepts the credentials, but no account was saved: the
     * audit entry says why (auto-provisioning off, the account of the name
     * belongs to another directory entry, it cannot be saved) and names
     * the account concerned.
     */
    private function logNotSaved(LdapUserProvisioner $provisioner, LdapAuthResult $result, ?User $existing): void
    {
        $account = $existing ?? LdapAccountMatch::accountNamed($result->username) ?? $this->getNamedAccount();
        $this->logLdapFailure($provisioner->getLastRefusal(), $account?->id);
    }

    /**
     * Check if credentials are valid without actually logging in.
     */
    public function validateCredentials(): bool
    {
        $valid = $this->validate();
        $this->validatedFor = $valid ? $this->credentialsHash() : null;
        return $valid;
    }

    /**
     * A hash of the credentials as submitted, to tell whether they changed
     * since validateCredentials() checked them.
     */
    private function credentialsHash(): string
    {
        return hash('sha256', $this->username . "\0" . $this->password);
    }

    /**
     * Whether the validated user has TOTP 2FA enabled.
     */
    public function requiresTotp(): bool
    {
        $user = $this->getUser();
        return $user !== null && $user->totp_enabled;
    }

    /**
     * Sign in the user of the credentials. Credentials validateCredentials()
     * accepted are not checked again (one bind of the directory per sign-in);
     * any others are validated first.
     */
    public function login(): bool
    {
        $validated = $this->validatedFor !== null && hash_equals($this->validatedFor, $this->credentialsHash());
        if ($validated || $this->validate()) {
            /** @var User $user Validated above — user exists */
            $user = $this->getUser();
            $duration = $this->rememberMe ? 3600 * 24 * 30 : 0;
            /** @var \yii\web\User<\yii\web\IdentityInterface> $userComponent */
            $userComponent = \Yii::$app->user;
            return $userComponent->login($user, $duration);
        }
        return false;
    }

    public function getUserModel(): ?User
    {
        return $this->getUser();
    }

    /**
     * Lookup the local User row for the submitted username.
     *
     * Includes inactive users when LDAP is enabled — an LDAP account that
     * ldap/sync deactivated must still resolve so the LDAP path can
     * re-enable it after a successful bind. validatePassword() refuses an
     * inactive local user, and validateViaLdap() an LDAP account
     * deactivated in Ansilume. For pure-local installs only active users
     * resolve, as {@see User::findByUsername()} finds them.
     *
     * The username names an account when it is equal but for its case
     * ({@see LdapAccountMatch::sameName()}): the column's collation also
     * takes `jürgen` for `jurgen` and `admin ` for `admin`. A username that
     * is no valid UTF-8 or longer than USERNAME_MAX_LENGTH names none.
     */
    protected function getUser(): ?User
    {
        if ($this->_user !== null) {
            return $this->_user;
        }
        $user = $this->getNamedAccount();
        $ldap = $this->ldapService();
        if (($ldap === null || !$ldap->isEnabled()) && $user !== null && !$user->isActive()) {
            $user = null;
        }
        $this->_user = $user;
        return $this->_user;
    }

    /**
     * The account the typed username names ({@see getUser()}), whatever its
     * source and status, or null: the object of the audit entries of a
     * refused sign-in. The name as typed is tried first, then as the rules
     * trimmed it ({@see accountOfName()}).
     */
    public function getNamedAccount(): ?User
    {
        foreach (array_unique([$this->typedUsername ?? $this->username, $this->username]) as $name) {
            $account = self::accountOfName($name);
            if ($account !== null) {
                return $account;
            }
        }
        return null;
    }

    /**
     * The account $name names: equal but for its case, and for blanks
     * around the stored name. The user form and the API stored a username
     * with blanks up to 2.18.0 (`bob ` pasted); since the sign-in trims
     * the typed name, such an account signed in no more (review of the AD
     * campaign). A name that is no valid UTF-8, longer than
     * USERNAME_MAX_LENGTH or only blanks names none.
     */
    private static function accountOfName(string $name): ?User
    {
        if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > self::USERNAME_MAX_LENGTH || trim($name) === '') {
            return null;
        }
        /** @var User|null $row */
        $row = User::find()->where(['username' => $name])->one();
        return $row !== null && LdapAccountMatch::sameName(trim((string)$row->username), trim($name)) ? $row : null;
    }

    private function ldapService(): ?LdapService
    {
        if (!\Yii::$app->has('ldapService')) {
            return null;
        }
        /** @var LdapService $svc */
        $svc = \Yii::$app->get('ldapService');
        return $svc;
    }

    private function ldapProvisioner(): ?LdapUserProvisioner
    {
        if (!\Yii::$app->has('ldapUserProvisioner')) {
            return null;
        }
        /** @var LdapUserProvisioner $svc */
        $svc = \Yii::$app->get('ldapUserProvisioner');
        return $svc;
    }

    private function rateLimiter(): ?LoginRateLimiter
    {
        if (!\Yii::$app->has('loginRateLimiter')) {
            return null;
        }
        /** @var LoginRateLimiter $limiter */
        $limiter = \Yii::$app->get('loginRateLimiter');
        return $limiter;
    }

    private function clientIp(): ?string
    {
        $request = \Yii::$app->has('request') ? \Yii::$app->request : null;
        return $request instanceof \yii\web\Request ? $request->getUserIP() : null;
    }

    /**
     * Audit a failed LDAP login attempt. Stays separate from the generic
     * USER_LOGIN_FAILED so operators can distinguish directory-side
     * failures from local-password failures in their SIEM. The object is
     * the account the attempt concerns, when one exists; the user stays
     * null, as nobody is signed in.
     */
    private function logLdapFailure(?string $reason, ?int $accountId): void
    {
        $this->audit(AuditLog::ACTION_LDAP_LOGIN_FAILED, $accountId, ['reason' => $reason ?? 'unknown']);
    }

    /**
     * @param array<string, string> $context
     */
    private function audit(string $action, ?int $accountId, array $context): void
    {
        if (!\Yii::$app->has('auditService')) {
            return;
        }
        /** @var \app\services\AuditService $audit */
        $audit = \Yii::$app->get('auditService');
        // A name of no account has no object, so that the audit log's
        // object_type filter lists only entries that name a user.
        $objectType = $accountId !== null ? 'user' : null;
        $audit->log($action, $objectType, $accountId, null, ['username' => $this->username] + $context);
    }
}
