#!/bin/bash
# Provisions the domain on the first start (empty volume /var/lib/samba),
# then runs samba in the foreground. smb.conf lives on the volume too.
set -euo pipefail

REALM="${AD_REALM:-AD.ANSILUME.TEST}"
DOMAIN="${AD_DOMAIN:-ANSILUME}"
ADMINPASS="${AD_ADMIN_PASSWORD:?AD_ADMIN_PASSWORD is required}"
STRONG_AUTH="${AD_LDAP_REQUIRE_STRONG_AUTH:-yes}"
CONF=/var/lib/samba/etc/smb.conf

if [ ! -f /var/lib/samba/private/sam.ldb ]; then
    echo "[ad-dc] provisioning ${REALM} (${DOMAIN})"
    rm -f /etc/samba/smb.conf
    samba-tool domain provision \
        --realm="${REALM}" --domain="${DOMAIN}" \
        --server-role=dc --dns-backend=SAMBA_INTERNAL \
        --host-name="$(hostname -s)" \
        --adminpass="${ADMINPASS}" \
        --use-rfc2307 \
        --option="dns forwarder = 127.0.0.11"
    mkdir -p /var/lib/samba/etc
    mv /etc/samba/smb.conf "$CONF"
fi

ln -sf "$CONF" /etc/samba/smb.conf
cp /var/lib/samba/private/krb5.conf /etc/krb5.conf

# 'ldap server require strong auth': yes (Samba's default, as an AD that
# requires LDAP signing) refuses simple binds over plain LDAP; 'no' allows them.
if grep -q 'ldap server require strong auth' "$CONF"; then
    sed -i "s/^\s*ldap server require strong auth.*/\tldap server require strong auth = ${STRONG_AUTH}/" "$CONF"
else
    sed -i "/^\[global\]/a \\\tldap server require strong auth = ${STRONG_AUTH}" "$CONF"
fi

echo "[ad-dc] starting samba (ldap server require strong auth = ${STRONG_AUTH})"
exec samba --foreground --no-process-group --debug-stdout
