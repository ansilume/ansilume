<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Production LDAP client backed by PHP's `ldap_*` functions.
 *
 * Connection lifecycle is owned by this class — callers are not expected
 * to know about \LDAP\Connection handles. The connection is opened lazily
 * on the first operation and closed via {@see close()} or destructor.
 *
 * The PHP ldap extension reports failures by returning false AND emitting
 * a PHP warning. Rather than sprinkle `@` everywhere (banned by the
 * project style guide), every call goes through {@see LdapCall::silently()} which
 * installs a no-op error handler for the duration of the call.
 */
class PhpLdapClient implements LdapClientInterface
{
    /** Why the client cannot be built: the PHP process has no ldap extension. */
    public const EXTENSION_NOT_LOADED = 'PHP ldap extension is not loaded.';

    /** Why a user search failed; the directory's error follows. */
    public const USER_SEARCH_FAILED = 'User search failed';

    /** A user search that names no single user: more than one entry matched, or the entry could not be read. */
    public const USER_SEARCH_NOT_ONE = 'User search answered more than one entry, or an entry that could not be read.';

    /** Why a group search failed; the directory's error follows. */
    public const GROUP_SEARCH_FAILED = 'Group search failed';

    /** The groups a page of the group search asks for, below Active Directory's MaxPageSize (1000). */
    public const GROUP_PAGE_SIZE = 500;

    /** The pages of the group search read at most: more fail the search ({@see GROUP_SEARCH_TOO_MANY}). */
    public const GROUP_PAGES_MAX = 200;

    /** Why a group search that answers more than GROUP_PAGES_MAX pages fails. */
    public const GROUP_SEARCH_TOO_MANY = 'more than 100000 groups';

    /**
     * A user bind refused before it is sent: the DN or the password holds a
     * NUL byte, which ldap_bind() refuses with a ValueError (up to 2.18.0 the
     * sign-in answered HTTP 500 and wrote no audit entry).
     */
    public const NUL_BYTE_REFUSED = 'User bind refused: the DN or password contains a NUL byte.';

    /** The configured service account (LDAP_BIND_DN, LDAP_BIND_PASSWORD) holds a NUL byte. */
    public const SERVICE_NUL_BYTE_REFUSED = 'Service account bind refused: LDAP_BIND_DN or LDAP_BIND_PASSWORD contains a NUL byte.';

    /** Why a user bind failed; the directory's error, or the reason of AD's sub-code, follows. */
    public const USER_BIND_FAILED = 'User bind failed';

    /**
     * A user bind that failed before the directory judged the password
     * (sprintf: the error, {@see LdapErrorText}): the connection was lost,
     * timed out, or the directory refused the bind for another reason than
     * the credentials. Up to 2.18.0 it was recorded as invalid credentials.
     */
    public const USER_BIND_NO_VERDICT = 'User bind failed before the directory judged the password: %s';

    /** Reading LDAP_BASE_DN itself failed; the error follows ({@see hasReadableSearchBases()}). */
    public const BASE_DN_READ_FAILED = 'Reading LDAP_BASE_DN failed';

    /** Reading LDAP_GROUP_BASE_DN itself failed; the error follows ({@see hasReadableSearchBases()}). */
    public const GROUP_BASE_DN_READ_FAILED = 'Reading LDAP_GROUP_BASE_DN failed';

    /**
     * The attributes every user search asks for besides the configured ones:
     * what tells a computer account from a person ({@see LdapEntry::isComputer()}).
     */
    public const KIND_ATTRIBUTES = ['objectClass', 'sAMAccountType'];

    /**
     * The result codes of a connection the directory or the network dropped
     * (libldap's LDAP_SERVER_DOWN -1 and LDAP_CONNECT_ERROR -11,
     * LDAP_UNAVAILABLE 52, and 81, LDAP_SERVER_DOWN of other libraries): the
     * client opens a new connection, binds the service account again and
     * repeats the search once. Up to 2.18.0 it kept the dead connection, and
     * after a restart or failover of a domain controller every further lookup
     * of an ldap/sync run failed (`Can't contact LDAP server`).
     */
    public const CONNECTION_LOST_CODES = [-1, -11, 52, 81];

    private LdapConfig $config;

    /** @var \LDAP\Connection|null Lazily opened connection handle. */
    private $connection = null;

    private bool $serviceBound = false;

    /**
     * Whether the directory answered on the open connection: a bind or a
     * search succeeded on it. Only such a connection can have been lost, so
     * only its failed service bind is tried once more on a new one
     * ({@see bindOn()}); reset by {@see close()}.
     */
    private bool $connectionWorked = false;

    /**
     * The seconds the last bind or search waited: a connection that failed
     * after LDAP_TIMEOUT failed for want of an answer ({@see LdapErrorText}).
     */
    private float $lastWait = 0.0;

    private ?string $lastError = null;

    public function __construct(LdapConfig $config)
    {
        if (!extension_loaded('ldap')) {
            throw new LdapException(self::EXTENSION_NOT_LOADED);
        }
        $this->config = $config;
    }

    public function getConfig(): LdapConfig
    {
        return $this->config;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function bindServiceAccount(): bool
    {
        if (!$this->config->isUsable()) {
            $this->lastError = 'LDAP not configured (host or base DN missing).';
            return false;
        }
        if (!$this->openConnection()) {
            return false;
        }
        if ($this->serviceBound) {
            return true;
        }
        $bindDn = $this->config->bindDn !== '' ? $this->config->bindDn : null;
        $bindPwd = $this->config->bindDn !== '' ? $this->config->bindPassword : null;
        if (str_contains((string)$bindDn . (string)$bindPwd, "\0")) {
            $this->lastError = self::SERVICE_NUL_BYTE_REFUSED;
            return false;
        }

        if (!$this->bindOn($bindDn, $bindPwd)) {
            // A new connection that could not be opened keeps its reason.
            if ($this->connection !== null) {
                $this->captureError('Service account bind failed');
            }
            return false;
        }
        $this->serviceBound = true;
        return true;
    }

    /**
     * A simple bind as the service account on the open connection, once more
     * on a new connection when the open one was lost (the domain controller
     * restarted, or dropped the connection a sign-in bound the user on).
     * Never on a connection that did not work: the bind of a domain
     * controller that cannot be reached, or that takes the connection and
     * never ends the TLS handshake, fails after one LDAP_TIMEOUT per entry
     * of LDAP_HOST. Up to the AD campaign's fixes it was sent twice, and
     * every LDAP sign-in waited twice as long, the PHP worker with it.
     */
    private function bindOn(?string $bindDn, #[\SensitiveParameter] ?string $bindPwd): bool
    {
        if ($this->bindOnce($bindDn, $bindPwd)) {
            return true;
        }
        if (!$this->connectionWorked || !$this->lostConnection()) {
            return false;
        }
        $this->close();
        return $this->openConnection() && $this->bindOnce($bindDn, $bindPwd);
    }

    /**
     * One simple bind as the service account on the open connection.
     *
     * @phpstan-impure
     */
    private function bindOnce(?string $bindDn, #[\SensitiveParameter] ?string $bindPwd): bool
    {
        $conn = $this->requireConnection();
        return $this->worked((bool)$this->waited(static fn () => ldap_bind($conn, $bindDn, $bindPwd)));
    }

    public function findUser(string $username): ?LdapEntry
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return null;
        }
        $filter = $this->fillFilter(LdapConfig::USER_FILTER_SETTING, $this->config->userFilter, $username);
        if ($filter === null) {
            return null;
        }
        return $this->searchOne($filter, array_merge([
            $this->config->attrUsername,
            $this->config->attrEmail,
            $this->config->attrDisplayName,
            $this->config->attrUid,
        ], self::KIND_ATTRIBUTES, AdAccountState::ATTRIBUTES));
    }

    public function findUserByUid(string $uid): ?LdapEntry
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return null;
        }
        if (!LdapUidFilter::isSearchable($this->config, $uid)) {
            return null;
        }
        return $this->searchOne(LdapUidFilter::of($this->config, $uid), [$this->config->attrUsername, $this->config->attrUid]);
    }

    /**
     * The one entry $filter finds under the base DN, or null: with no last
     * error when it finds none, with the reason when the search failed or
     * found more than one entry.
     *
     * @param list<string> $attrs
     */
    private function searchOne(string $filter, array $attrs): ?LdapEntry
    {
        // sizelimit=2 — we want exactly one match; allow 2 so we can detect ambiguity.
        $result = $this->search($filter, $attrs);
        if ($result === null) {
            // The search failed, or did not run to the end here (a referral
            // to another server, a size or administrative limit): it says
            // nothing about the user.
            $this->lastError ??= $this->errorOf(self::USER_SEARCH_FAILED);
            return null;
        }
        $conn = $this->requireConnection();
        $count = LdapCall::silently(static fn () => ldap_count_entries($conn, $result));
        if ($count === 0) {
            // The search ran and found no entry: the directory has no such user.
            return null;
        }
        // More than one entry means an ambiguous filter — refuse to guess;
        // a negative count means the answer could not be read.
        $entry = $count === 1 ? LdapCall::silently(static fn () => ldap_first_entry($conn, $result)) : false;
        if (!($entry instanceof \LDAP\ResultEntry)) {
            $this->lastError = self::USER_SEARCH_NOT_ONE;
            return null;
        }
        return LdapEntryReader::entry($conn, $entry, $this->config->binaryAttributes);
    }

    /**
     * A search of at most 2 entries under the base DN that ran to the end,
     * or null; once more on a new connection when the connection was lost.
     *
     * @param list<string> $attrs
     */
    private function search(string $filter, array $attrs): ?\LDAP\Result
    {
        $result = $this->trySearch($filter, $attrs);
        if ($result === null && $this->lostConnection() && $this->reconnect()) {
            $result = $this->trySearch($filter, $attrs);
        }
        return $result;
    }

    /**
     * @param list<string> $attrs
     */
    private function trySearch(string $filter, array $attrs): ?\LDAP\Result
    {
        $conn = $this->requireConnection();
        $base = $this->config->baseDn;
        $result = $this->waited(static fn () => ldap_search($conn, $base, $filter, $attrs, 0, 2));
        $ok = $result instanceof \LDAP\Result && LdapCall::silently(static fn () => ldap_errno($conn)) === 0;
        return $this->worked($ok) && $result instanceof \LDAP\Result ? $result : null;
    }

    /**
     * Whether the last operation failed because the connection was lost
     * ({@see CONNECTION_LOST_CODES}).
     */
    private function lostConnection(): bool
    {
        $conn = $this->connection;
        return $conn !== null && in_array(LdapCall::silently(static fn () => ldap_errno($conn)), self::CONNECTION_LOST_CODES, true);
    }

    /**
     * A new connection with the service account bound, the last error
     * cleared; false with the bind's error.
     */
    private function reconnect(): bool
    {
        $this->close();
        $this->lastError = null;
        return $this->bindServiceAccount();
    }

    /**
     * Read LDAP_BASE_DN, and LDAP_GROUP_BASE_DN when it is set, each as one
     * entry (base scope, no attribute): a base that does not exist, or a
     * bind that may not read it (an anonymous bind of Active Directory),
     * fails with the directory's error. Up to 2.18.0 ldap/test-connection
     * checked the bind only and said OK for both.
     */
    public function hasReadableSearchBases(): bool
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return false;
        }
        $bases = [self::BASE_DN_READ_FAILED => $this->config->baseDn];
        if ($this->config->groupBaseDn !== '') {
            $bases[self::GROUP_BASE_DN_READ_FAILED] = $this->config->groupBaseDn;
        }
        foreach ($bases as $context => $base) {
            $conn = $this->requireConnection();
            $result = $this->waited(static fn () => ldap_read($conn, $base, '(objectClass=*)', ['1.1']));
            if (!$this->worked($result instanceof \LDAP\Result && LdapCall::silently(static fn () => ldap_errno($conn)) === 0)) {
                $this->captureError($context);
                return false;
            }
        }
        return true;
    }

    public function hasGroupOfKey(string $key): ?bool
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return null;
        }
        $read = LdapGroupKeyRead::of($this->requireConnection(), $this->config, $key);
        $this->lastError = $read['error'];
        return $read['exists'];
    }

    public function bindAsUser(string $dn, #[\SensitiveParameter] string $password): bool
    {
        // Empty password protection: many directory servers grant an
        // "unauthenticated" bind for empty passwords (RFC 4513 §5.1.2)
        // which would let any known DN log in. Refuse outright.
        if ($password === '' || $dn === '') {
            $this->lastError = 'Empty DN or password rejected.';
            return false;
        }
        if (str_contains($dn . $password, "\0")) {
            $this->lastError = self::NUL_BYTE_REFUSED;
            return false;
        }
        if (!$this->openConnection()) {
            return false;
        }
        $conn = $this->requireConnection();
        $ok = $this->worked((bool)$this->waited(static fn () => ldap_bind($conn, $dn, $password)));
        if (!$ok) {
            $this->captureBindRefusal();
            $this->serviceBound = false;
            return false;
        }
        // After a successful user bind we lose service-account privileges.
        $this->serviceBound = false;
        return true;
    }

    public function findUserGroups(string $userDn): array
    {
        $names = [];
        foreach ($this->findUserGroupEntries($userDn) as $group) {
            if ($group->name !== '') {
                $names[] = $group->name;
            }
        }
        return $names;
    }

    /**
     * The groups of the user, read page by page with the paged results
     * control (RFC 2696, {@see GROUP_PAGE_SIZE} a page): Active Directory
     * answers a search without it with at most MaxPageSize (1000) entries
     * and `Size limit exceeded`, so up to 2.18.0 the sign-in of a user in
     * more groups failed. A directory that does not know the control
     * answers every entry at once.
     */
    public function findUserGroupEntries(string $userDn): array
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return [];
        }
        $filter = $this->fillFilter(LdapConfig::GROUP_FILTER_SETTING, $this->config->groupFilter, $userDn);
        if ($filter === null) {
            return [];
        }
        $groups = $this->readGroups($filter);
        if ($groups === null && $this->lostConnection() && $this->reconnect()) {
            // A paged search's cookie belongs to its connection: from page one.
            $groups = $this->readGroups($filter);
        }
        return $groups ?? [];
    }

    /**
     * Every page of the group search, or null with the last error set.
     *
     * @return list<LdapGroup>|null
     */
    private function readGroups(string $filter): ?array
    {
        $groups = [];
        $cookie = '';
        $pages = 0;
        do {
            $page = $this->groupPage($filter, $cookie);
            if ($page === null) {
                // The search failed, did not run to the end here (a referral, a
                // size limit), or its answer could not be read: that says
                // nothing about the user's groups.
                return null;
            }
            array_push($groups, ...$page['groups']);
            $cookie = $page['cookie'];
            $pages++;
        } while ($cookie !== '' && $pages < self::GROUP_PAGES_MAX);
        if ($cookie !== '') {
            $this->lastError = self::GROUP_SEARCH_FAILED . ': ' . self::GROUP_SEARCH_TOO_MANY;
            return null;
        }
        return $groups;
    }

    /**
     * One page of the group search: its groups and the cookie of the next
     * page ('' after the last), or null with the last error set.
     *
     * @return array{groups: list<LdapGroup>, cookie: string}|null
     */
    private function groupPage(string $filter, string $cookie): ?array
    {
        $conn = $this->requireConnection();
        $base = $this->config->groupSearchBase();
        $attr = $this->config->groupNameAttr;
        $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => self::GROUP_PAGE_SIZE, 'cookie' => $cookie]]];
        $result = $this->waited(
            static fn () => ldap_search($conn, $base, $filter, [$attr], 0, -1, -1, LDAP_DEREF_NEVER, $controls),
        );
        $code = -1;
        $answered = [];
        $parsed = $result instanceof \LDAP\Result && (bool)LdapCall::silently(
            static function () use ($conn, $result, &$code, &$answered): bool {
                $matchedDn = null;
                $message = null;
                $referrals = null;
                return ldap_parse_result($conn, $result, $code, $matchedDn, $message, $referrals, $answered);
            },
        );
        $entries = $parsed && $code === 0 ? LdapCall::silently(static fn () => ldap_get_entries($conn, $result)) : false;
        if (!is_array($entries)) {
            $this->lastError = $code > 0
                ? self::GROUP_SEARCH_FAILED . ': ' . ldap_err2str($code)
                : $this->errorOf(self::GROUP_SEARCH_FAILED);
            return null;
        }
        $this->connectionWorked = true;
        $next = $answered[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
        return ['groups' => LdapEntryReader::groups($entries, strtolower($attr)), 'cookie' => is_string($next) ? $next : ''];
    }

    public function close(): void
    {
        if ($this->connection !== null) {
            $conn = $this->connection;
            LdapCall::silently(static fn () => ldap_unbind($conn));
            $this->connection = null;
            $this->serviceBound = false;
        }
        $this->connectionWorked = false;
    }

    public function __destruct()
    {
        $this->close();
    }

    // -------- internal helpers --------

    /**
     * Open a connection if one isn't already open ({@see LdapConnector}):
     * none while a setting cannot be used, every operation bounded by
     * LDAP_TIMEOUT.
     */
    private function openConnection(): bool
    {
        if ($this->connection !== null) {
            return true;
        }
        $opened = LdapConnector::open($this->config);
        if ($opened['connection'] === null) {
            $this->lastError = $opened['error'];
            return false;
        }
        $this->connection = $opened['connection'];
        return true;
    }

    /**
     * Return the connection handle, asserting it is open.
     *
     * @return \LDAP\Connection
     */
    private function requireConnection()
    {
        if ($this->connection === null) {
            throw new LdapException('LDAP connection is not open.');
        }
        return $this->connection;
    }

    /**
     * Escape user input for safe inclusion in an LDAP filter.
     * Uses ldap_escape() with LDAP_ESCAPE_FILTER to neutralise *, (, ),
     * \ and NUL — preventing filter injection.
     */
    private function escapeFilter(string $value): string
    {
        return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
    }

    /**
     * The filter of $setting with the escaped value, or null with the last
     * error set when the configured filter is invalid ({@see LdapFilterTemplate}).
     */
    private function fillFilter(string $setting, string $template, string $value): ?string
    {
        try {
            return LdapFilterTemplate::fill($setting, $template, $this->escapeFilter($value));
        } catch (LdapException $e) {
            $this->lastError = $e->getMessage();
            return null;
        }
    }

    /**
     * Keep why the directory refused a user's bind: the reason of Active
     * Directory's sub-code when its diagnostic message has one
     * ({@see AdBindRefusal}), else the directory's error; a bind that failed
     * before the directory judged the password (no answer, a lost
     * connection, another result than invalid credentials) as
     * {@see USER_BIND_NO_VERDICT}. The diagnostic message of a judged
     * password is never kept.
     */
    private function captureBindRefusal(): void
    {
        $conn = $this->requireConnection();
        if (LdapCall::silently(static fn () => ldap_errno($conn)) !== LdapErrorText::INVALID_CREDENTIALS) {
            $this->lastError = sprintf(self::USER_BIND_NO_VERDICT, $this->errorOf(self::USER_BIND_FAILED));
            return;
        }
        $this->lastError = AdBindRefusal::ofConnection($conn) ?? $this->errorOf(self::USER_BIND_FAILED);
    }

    private function captureError(string $context): void
    {
        $this->lastError = $this->errorOf($context);
    }

    /**
     * $context with the connection's last error ({@see LdapErrorText}). A
     * connection whose operation timed out is closed: the next operation
     * opens a new one, so that a domain controller that no longer answers
     * costs one LDAP_TIMEOUT, and a lookup after it fails at the bind.
     */
    private function errorOf(string $context): string
    {
        if ($this->connection === null) {
            return $context . ': no connection';
        }
        $conn = $this->connection;
        $text = LdapConnector::errorOf($conn, $context, $this->config->timeout, $this->lastWait);
        if (LdapCall::silently(static fn () => ldap_errno($conn)) === LdapErrorText::TIMED_OUT) {
            $this->close();
        }
        return $text;
    }

    /**
     * $ok, and the connection as one that worked when it is true.
     */
    private function worked(bool $ok): bool
    {
        $this->connectionWorked = $this->connectionWorked || $ok;
        return $ok;
    }

    /**
     * A bind or a search run {@see LdapCall::silently()}, with the seconds it waited
     * kept as {@see $lastWait}.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function waited(callable $fn)
    {
        $start = microtime(true);
        try {
            return LdapCall::silently($fn);
        } finally {
            $this->lastWait = microtime(true) - $start;
        }
    }
}
