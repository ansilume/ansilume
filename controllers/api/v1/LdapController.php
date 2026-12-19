<?php

declare(strict_types=1);

namespace app\controllers\api\v1;

use app\components\SubmittedText;
use app\models\AuditLog;
use app\services\LoginRateLimiter;
use app\services\ldap\LdapAuthResult;
use app\services\ldap\LdapManagedRoles;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSyncStatus;

/**
 * API v1: LDAP administration endpoints.
 *
 * GET  /api/v1/admin/ldap/test           — connection diagnostic snapshot and
 *                                          the last runs of ldap/sync
 * POST /api/v1/admin/ldap/test           — verify a username (and optionally a
 *                                          password) against the directory
 *
 * Restricted to admins only — exposing connection state or letting an
 * untrusted caller probe usernames would leak directory membership.
 *
 * Never returns the bind password, the user's password, or any other secret.
 * A failure names its reason (LdapService::getLastError()): no such user, a
 * refused bind, a failed service bind or group search, as web/openapi.yaml
 * documents; the endpoint is an admin's diagnostic, and its lookup without a
 * password tells whether a user exists anyway. Up to 2.18.0 this comment
 * promised generic messages that it never gave.
 *
 * A test with a password binds as the user: Active Directory counts a
 * wrong password toward the account's lockout (badPwdCount), like a failed
 * sign-in, so it counts against the sign-in throttle of the directory
 * account too ({@see LoginRateLimiter::attemptAccount()}): while the
 * account's sign-ins are throttled the test sends no bind and answers
 * LdapService::ACCOUNT_THROTTLED, and a test that passes starts the
 * account's window again. Up to the review of the AD campaign the test
 * bound without the throttle, and an admin token sent wrong passwords to
 * any directory account without a limit. ldap.test.performed records who tested which username, whether
 * a password was sent, whether the user's bind was sent and what it gave
 * (`user_bind`: LdapService::USER_BIND_*, null when none was sent) and the
 * reason of a failure (`error`), never the password.
 */
class LdapController extends BaseApiController
{
    protected function apiAccessRules(): array
    {
        return [
            'test' => 'admin',
        ];
    }

    /**
     * Run a connection diagnostic.
     *
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionTest(): array
    {
        if (!$this->userCan('admin')) {
            return $this->error('Forbidden.', 403);
        }

        $svc = $this->ldap();
        if ($svc === null) {
            return $this->error('LDAP service is not registered.', 503);
        }

        $body = (array)\Yii::$app->request->bodyParams;
        // A username or password that is no text, such as a list, answers
        // 422 before the directory is asked: up to 2.18.0 its (string) cast
        // answered 500.
        $notText = SubmittedText::refusalOf($body, ['username', 'password']);
        if ($notText !== null) {
            return $this->error($notText, 422);
        }
        $diagnostic = $svc->diagnose();
        $username = (string)SubmittedText::of($body['username'] ?? null);
        $password = (string)SubmittedText::of($body['password'] ?? null);

        $userResult = null;
        if ($username !== '') {
            // If a password is provided we run a full authenticate (verifies
            // the bind). Otherwise we just look the user up — useful for
            // checking that the search filter resolves a known account.
            $result = $password !== ''
                ? $this->authenticateThrottled($svc, $username, $password)
                : $svc->lookupByUsername($username);

            if ($result !== null) {
                $userResult = [
                    'found' => true,
                    'dn' => $result->dn,
                    'uid' => $result->uid,
                    'username' => $result->username,
                    'email' => $result->email,
                    'display_name' => $result->displayName,
                    'groups' => $result->groups,
                    'group_dns' => $result->groupDns,
                    'mapped_roles' => $result->roles,
                    'roles_managed' => $result->rolesManaged,
                    'default_roles' => LdapManagedRoles::defaultRoles(),
                ];
            } else {
                $userResult = [
                    'found' => false,
                    'error' => $svc->getLastError(),
                ];
            }
        }

        // Audit every test invocation. Operators want to know who poked the
        // directory. Stored fields stay metadata-only — never the password.
        $this->audit($username, $password !== '', $diagnostic['service_bind'], $userResult, $password !== '' ? $svc->getLastUserBind() : null);

        return $this->success([
            'connection' => $diagnostic,
            'user' => $userResult,
            'sync' => $this->syncStatus($svc),
        ]);
    }

    /**
     * Bind as $username with $password, counted against the sign-in throttle
     * of the directory account the user search finds, as a sign-in is
     * ({@see \app\models\LoginForm}); a bind that passes clears the
     * counters of the username and the account.
     */
    private function authenticateThrottled(LdapService $svc, string $username, #[\SensitiveParameter] string $password): ?LdapAuthResult
    {
        $limiter = \Yii::$app->has('loginRateLimiter') ? \Yii::$app->get('loginRateLimiter') : null;
        if (!$limiter instanceof LoginRateLimiter) {
            return $svc->authenticate($username, $password);
        }
        $account = null;
        $result = $svc->authenticate($username, $password, static function (string $uid) use ($limiter, &$account): bool {
            $account = $uid;
            return $limiter->attemptAccount($uid);
        });
        if ($result !== null) {
            $limiter->succeeded($username, null, $account);
        }
        return $result;
    }

    /**
     * The runs of ldap/sync (LdapSyncStatus) and what bin/diagnose says of
     * them, while LDAP is enabled; null otherwise. Up to the review of the
     * AD campaign only /metrics and bin/diagnose said whether the sync that
     * offboarding depends on still ran.
     *
     * @return array{last_run_at: int|null, last_exit_code: int|null, last_success_at: int|null, level: string, text: string}|null
     */
    private function syncStatus(LdapService $svc): ?array
    {
        if (!$svc->isEnabled()) {
            return null;
        }
        $status = (new LdapSyncStatus(\Yii::$app->db))->read();
        return [
            'last_run_at' => $status['last_run_at'] ?? null,
            'last_exit_code' => $status['last_exit_code'] ?? null,
            'last_success_at' => $status['last_success_at'] ?? null,
        ] + LdapSyncStatus::assess($status, time());
    }

    private function ldap(): ?LdapService
    {
        if (!\Yii::$app->has('ldapService')) {
            return null;
        }
        /** @var LdapService $svc */
        $svc = \Yii::$app->get('ldapService');
        return $svc;
    }

    /**
     * @param array{found: bool, error?: string|null}|array<string, mixed>|null $userResult
     */
    private function audit(string $username, bool $passwordProvided, bool $bindOk, ?array $userResult, ?string $userBind): void
    {
        if (!\Yii::$app->has('auditService')) {
            return;
        }
        /** @var \app\services\AuditService $audit */
        $audit = \Yii::$app->get('auditService');
        $audit->log(
            AuditLog::ACTION_LDAP_TEST_PERFORMED,
            'ldap',
            null,
            null,
            [
                'username' => $username !== '' ? $username : null,
                'password_provided' => $passwordProvided,
                'service_bind' => $bindOk,
                'user_found' => $userResult['found'] ?? null,
                'user_bind' => $userBind,
                'error' => $userResult['error'] ?? null,
            ],
        );
    }
}
