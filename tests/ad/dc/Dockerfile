# Samba 4 Active Directory domain controller of the AD test bed (tests/ad).
# A throwaway test directory: never use this image for anything else.
FROM debian:trixie@sha256:3cda3ca472ce45507a5109c6a3907093e24d9ae67d55954c9a07a45665dafba2

ENV DEBIAN_FRONTEND=noninteractive
RUN echo 'krb5-config krb5-config/default_realm string AD.ANSILUME.TEST' | debconf-set-selections \
 && echo 'krb5-config krb5-config/add_servers_realm string AD.ANSILUME.TEST' | debconf-set-selections \
 && apt-get update \
 && apt-get install -y --no-install-recommends \
      samba samba-ad-dc samba-ad-provision samba-dsdb-modules samba-vfs-modules \
      winbind krb5-user ldb-tools ldap-utils python3-samba \
      openssl ca-certificates \
 && rm -rf /var/lib/apt/lists/* \
 && rm -f /etc/samba/smb.conf

COPY entrypoint.sh /usr/local/bin/ad-entrypoint.sh
RUN chmod +x /usr/local/bin/ad-entrypoint.sh
EXPOSE 53 88 389 636
ENTRYPOINT ["/usr/local/bin/ad-entrypoint.sh"]
