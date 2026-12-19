<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\commands\LdapController;
use app\components\SubmittedText;
use app\models\PasswordResetRequestForm;
use app\models\User;
use app\models\UserForm;
use app\services\ldap\LdapConsoleLines;
use app\services\ldap\LdapManagedRoles;
use app\services\ldap\LdapService;
use PHPUnit\Framework\TestCase;

/**
 * The update notes and docs/ldap.md of the surface fixes of the AD
 * campaign (SURF-03 to SURF-15) quote the code's messages, and the .env
 * examples name a group filter that can match.
 *
 * Regression SURF-15: the docs promised what the code did not do (a role
 * granted to an LDAP user lasts, a posixGroup filter by member), and said
 * nothing of the lockout a test with a password counts toward, nor where a
 * directory user resets their password.
 */
final class LdapSurfaceUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    private const UPDATING = 'docs/updating.md';

    private const LDAP = 'docs/ldap.md';

    public function testTheUpdateSectionSaysWhatChangedAndHowToGoBack(): void
    {
        $section = $this->flat(self::UPDATING, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        foreach (
            [
                '`Syntax error: "(" unexpected`',
                '`' . User::LDAP_UID_TAKEN . '`',
                '`' . sprintf(SubmittedText::NOT_TEXT, 'username') . '`',
                '`identity: {<field>: {from, to}}`',
                '`via: sync`',
                '`via: sign-in`',
                '(`user_bind`)',
                '`default_roles`',
                '`groupOfNames`',
                'takes `q` and `auth_source`',
                'before going back, make sure no value of `.env` holds `(`, `)`, `&`, `|` or a blank unquoted',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        }
    }

    public function testLdapMdQuotesTheMessagesOfTheCode(): void
    {
        $ldap = $this->flat(self::LDAP);
        foreach (
            [
                '`' . UserForm::LDAP_PASSWORD_REFUSED . '`',
                '`' . LdapManagedRoles::REFUSED . '`',
                '`' . User::LDAP_UID_TAKEN . '`',
                '`' . PasswordResetRequestForm::DIRECTORY_NOTE . '`',
                '`[ldap] Also holds: ' . sprintf(LdapConsoleLines::TEST_USER_DEFAULT_ROLES, 'viewer') . '`',
                // The AD re-test's nits: test-user's default role, ldap/sync's
                // changes and stop, the CA file.
                '`[ldap] Mapped roles: ' . sprintf(LdapConsoleLines::TEST_USER_DEFAULT_ROLE, 'viewer') . '`',
                '`' . trim(sprintf(LdapController::SYNC_CHANGED, '<username>', sprintf(LdapConsoleLines::SYNC_PREVIEW_ROLES, '<added>', '<removed>'))) . '`',
                '`' . strstr(LdapController::SYNC_STOPPED, ' updated=', true) . ' updated=<n> …`',
                '(`CA file: ' . sprintf(LdapConsoleLines::CA_FILE_LEGACY, '…') . '`)',
                '(`chmod 644 ldap-ca.pem`)',
                '`' . LdapService::USER_BIND_ACCEPTED . '`, `' . LdapService::USER_BIND_REFUSED . '`, `' . LdapService::USER_BIND_NO_VERDICT . '`',
                '`GET /api/v1/users?q=<text>&auth_source=ldap`',
                'a wrong password counts toward Active Directory\'s lockout of the account',
            ] as $needle
        ) {
            $this->assertMentions($needle, $ldap, self::LDAP);
        }
    }

    public function testTheEnvExamplesNameAGroupFilterThatMatchesAMembersDn(): void
    {
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $text = $this->read($file);
            $this->assertStringContainsString('(&(objectClass=groupOfNames)(member=%s))', $text, $file);
            $this->assertStringNotContainsString('(&(objectClass=posixGroup)(member=%s))', $text, $file);
        }
    }
}
