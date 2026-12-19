<?php

declare(strict_types=1);

return [
    'version' => (function () {
        $path = dirname(__DIR__) . '/VERSION';
        return file_exists($path) ? trim((string)file_get_contents($path)) ?: 'dev' : 'dev';
    })(),
    'appBaseUrl' => rtrim($_ENV['APP_URL'] ?? 'http://localhost:8080', '/'),
    'adminEmail' => $_ENV['ADMIN_EMAIL'] ?? 'admin@example.com',
    'senderEmail' => $_ENV['SENDER_EMAIL'] ?? 'noreply@example.com',
    'senderName' => 'Ansilume',
    'jobWorkspacePath' => $_ENV['JOB_WORKSPACE_PATH'] ?? '/tmp/ansilume/jobs',
    'jobLogPath' => $_ENV['JOB_LOG_PATH'] ?? '/var/www/runtime/job-logs',
    // Comma-separated IP ranges whose runners and proxies count as internal;
    // empty means loopback, RFC 1918 and IPv6 unique local addresses. A value
    // replaces those defaults.
    'runnerTrustedNetworks' => (string)($_ENV['RUNNER_TRUSTED_NETWORKS'] ?? ''),
    'ldap' => [
        'enabled' => filter_var($_ENV['LDAP_ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN),
        // One domain controller or several (blanks or commas between them),
        // each a host name, an address or an ldap:// / ldaps:// URI (LdapHosts).
        'host' => (string)($_ENV['LDAP_HOST'] ?? ''),
        'port' => (int)($_ENV['LDAP_PORT'] ?? 389),
        // 'none' = plain 389, 'starttls' = upgrade on 389, 'ldaps' = implicit TLS on 636.
        // These three are passed as set: LdapSettings refuses a value it does
        // not know instead of reading it as another (a typo of encryption
        // connected without TLS, of verifyPeer turned verification off).
        'encryption' => (string)($_ENV['LDAP_ENCRYPTION'] ?? ''),
        'verifyPeer' => (string)($_ENV['LDAP_VERIFY_PEER'] ?? ''),
        // Seconds for the connect, the TLS handshake and every operation.
        'timeout' => (string)($_ENV['LDAP_TIMEOUT'] ?? ''),
        // The PEM file of the CA(s) that issued the directory's certificate.
        'caCert' => (string)($_ENV['LDAP_CA_CERT'] ?? ''),
        'baseDn' => (string)($_ENV['LDAP_BASE_DN'] ?? ''),
        // Service-account credentials used for user lookups and group membership queries.
        'bindDn' => (string)($_ENV['LDAP_BIND_DN'] ?? ''),
        'bindPassword' => (string)($_ENV['LDAP_BIND_PASSWORD'] ?? ''),
        // Or a file that holds the password (a Docker secret): no .env parser reads it.
        'bindPasswordFile' => (string)($_ENV['LDAP_BIND_PASSWORD_FILE'] ?? ''),
        // Filter applied when searching for a user by submitted username. Every %s
        // (or %1$s) takes the escaped username, %% is a literal %. Typical values:
        //   AD:       (&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))
        //   OpenLDAP: (&(objectClass=inetOrgPerson)(uid=%s))
        'userFilter' => (string)($_ENV['LDAP_USER_FILTER'] ?? \app\services\ldap\LdapConfig::DEFAULT_USER_FILTER),
        // Directory attributes — the defaults target Active Directory; override for OpenLDAP.
        'attrUsername' => (string)($_ENV['LDAP_ATTR_USERNAME'] ?? 'sAMAccountName'),
        'attrEmail' => (string)($_ENV['LDAP_ATTR_EMAIL'] ?? 'mail'),
        'attrDisplayName' => (string)($_ENV['LDAP_ATTR_DISPLAY_NAME'] ?? 'displayName'),
        // Stable identifier — objectGUID on AD, entryUUID on OpenLDAP. Survives renames.
        'attrUid' => (string)($_ENV['LDAP_ATTR_UID'] ?? 'objectGUID'),
        // Group lookup — use %s for the user DN returned by the initial search.
        // The default finds direct members only; Active Directory resolves
        // nested groups with (&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%s)).
        'groupFilter' => (string)($_ENV['LDAP_GROUP_FILTER'] ?? '(&(objectClass=group)(member=%s))'),
        'groupNameAttr' => (string)($_ENV['LDAP_GROUP_NAME_ATTR'] ?? 'cn'),
        // Where groups are searched; empty searches under the base DN.
        'groupBaseDn' => (string)($_ENV['LDAP_GROUP_BASE_DN'] ?? ''),
        // The JSON object of directory group names or DNs to Ansilume roles, as
        // set: LdapRoleMapping checks it, and a value that does not parse
        // refuses every LDAP sign-in instead of revoking every mapped role.
        'roleMapping' => (string)($_ENV['LDAP_ROLE_MAPPING'] ?? ''),
        // Role assigned when no group mapping matches. Empty = no role.
        'defaultRole' => (string)($_ENV['LDAP_DEFAULT_ROLE'] ?? ''),
        // Create a local account automatically on first successful bind.
        'autoProvision' => filter_var($_ENV['LDAP_AUTO_PROVISION'] ?? true, FILTER_VALIDATE_BOOLEAN),
        // ldap/sync stops, changing nothing, when it would disable more than this
        // share (0-100) of the active LDAP accounts because the directory has no
        // entry of them: a wrong base DN or filter looks like everyone left.
        // LdapConfig reads it (DEFAULT_SYNC_MAX_MISSING_PERCENT when unset).
        'syncMaxMissingPercent' => (string)($_ENV['LDAP_SYNC_MAX_MISSING_PERCENT'] ?? ''),
        // ldap/sync stops, changing nothing, when it would revoke a role from
        // more than this share (0-100) of the LDAP accounts that hold it: a
        // group filter or a mapping key that matches nothing looks like every
        // user left their groups. LdapConfig reads it
        // (DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT when unset).
        'syncMaxRoleRemovalPercent' => (string)($_ENV['LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT'] ?? ''),
    ],
];
