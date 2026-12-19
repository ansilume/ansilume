#!/usr/bin/env python3
"""Seed of the AD test bed (tests/ad): runs inside the Samba DC container.

Re-runnable: it deletes the objects it creates (its OUs with their subtrees)
and creates them anew. objectGUIDs change on every run, so accounts that
Ansilume provisioned before keep a stale user.ldap_uid: tests/ad/run.sh
installs Ansilume anew before it seeds.

The passwords come from the environment that run.sh generates for each run
(AD_USER_PASSWORD for every user and the computer account, AD_SERVICE_PASSWORD
for svc-ansilume); none is kept in the repository.

Run:  docker exec -e AD_USER_PASSWORD=… -e AD_SERVICE_PASSWORD=… \
          ansilume-ad-dc-dc-1 python3 /seed/seed.py [--bulk N]
"""
import argparse
import os
import sys
import time

import ldb
from samba.auth import system_session
from samba.param import LoadParm
from samba.samdb import SamDB
from samba.dcerpc import security
from samba.ndr import ndr_unpack

PASSWORD = os.environ["AD_USER_PASSWORD"]          # every seeded user
SVC_PASSWORD = os.environ["AD_SERVICE_PASSWORD"]   # svc-ansilume (the service account)
MAIL_DOMAIN = "ad.ansilume.test"

lp = LoadParm()
lp.load_default()
samdb = SamDB(url="/var/lib/samba/private/sam.ldb", session_info=system_session(), lp=lp)
DOMAIN_DN = str(samdb.domain_dn())


def dn(rel):
    return ldb.Dn(samdb, rel + "," + DOMAIN_DN)


def exists(d):
    try:
        return len(samdb.search(base=d, scope=ldb.SCOPE_BASE, attrs=["dn"])) == 1
    except ldb.LdbError:
        return False


def tree_delete(d):
    if exists(d):
        samdb.delete(d, ["tree_delete:1"])
        print("deleted", d)


def add_ou(rel):
    d = dn(rel)
    if not exists(d):
        samdb.add({"dn": d, "objectClass": "organizationalUnit"})


def set_attrs(d, **attrs):
    m = ldb.Message()
    m.dn = d
    for name, value in attrs.items():
        m[name] = ldb.MessageElement(value, ldb.FLAG_MOD_REPLACE, name)
    samdb.modify(m)


def user(sam, cn, ou, given=None, surname=None, display=None, mail="default",
         upn=None, password=PASSWORD, must_change=False):
    """Create a user with the exact CN, then set the attributes."""
    parent = dn(ou)
    samdb.newuser(sam, password, userou=ou, givenname=given, surname=surname,
                  force_password_change_at_next_login_req=must_change,
                  useusernameascn=True)
    created = ldb.Dn(samdb, "CN=%s,%s" % (sam, parent))
    target = ldb.Dn(samdb, str(parent))
    target.add_child(ldb.Dn(samdb, "CN=x"))
    target.set_component(0, "CN", cn)
    if str(created).lower() != str(target).lower():
        samdb.rename(created, target)
    attrs = {"displayName": display or cn,
             "userPrincipalName": upn or "%s@%s" % (sam, MAIL_DOMAIN)}
    if mail == "default":
        attrs["mail"] = "%s@%s" % (sam, MAIL_DOMAIN)
    elif mail is not None:
        attrs["mail"] = mail
    set_attrs(target, **attrs)
    return target


def group(cn, ou, sam=None, description=None):
    d = ldb.Dn(samdb, str(dn(ou)))
    d.add_child(ldb.Dn(samdb, "CN=x"))
    d.set_component(0, "CN", cn)
    rec = {"dn": d, "objectClass": "group", "sAMAccountName": sam or cn,
           "groupType": str(-2147483646)}  # global security group
    if description:
        rec["description"] = description
    samdb.add(rec)
    return d


def add_members(group_dn, member_dns):
    m = ldb.Message()
    m.dn = group_dn
    m["member"] = ldb.MessageElement([str(x) for x in member_dns], ldb.FLAG_MOD_ADD, "member")
    samdb.modify(m)


def rid_of(d):
    res = samdb.search(base=d, scope=ldb.SCOPE_BASE, attrs=["objectSid"])
    sid = ndr_unpack(security.dom_sid, res[0]["objectSid"][0])
    return int(str(sid).split("-")[-1])


def filetime(ts):
    return str(int((ts + 11644473600) * 10000000))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--bulk", type=int, default=1200)
    args = ap.parse_args()
    t0 = time.time()

    # Objects of earlier runs. A group that is still the primary group of a
    # user (pgroup) cannot be deleted: give those users Domain Users (513) first.
    for rel in ("OU=Departments", "OU=Service Accounts", "OU=External"):
        if exists(dn(rel)):
            for e in samdb.search(base=dn(rel), scope=ldb.SCOPE_SUBTREE,
                                  expression="(&(objectClass=user)(!(primaryGroupID=513))(!(objectClass=computer)))",
                                  attrs=["dn"]):
                set_attrs(e.dn, primaryGroupID="513")
    for rel in ("OU=Departments", "OU=Service Accounts", "OU=External"):
        tree_delete(dn(rel))

    for rel in ("OU=Departments", "OU=Users,OU=Departments",
                "OU=Ansilume,OU=Users,OU=Departments", "OU=Finance,OU=Users,OU=Departments",
                "OU=Bulk,OU=Users,OU=Departments", "OU=Groups,OU=Departments",
                "OU=Service Accounts", "OU=External"):
        add_ou(rel)

    ans = "OU=Ansilume,OU=Users,OU=Departments"
    fin = "OU=Finance,OU=Users,OU=Departments"
    grp = "OU=Groups,OU=Departments"

    samdb.transaction_start()
    try:
        svc = user("svc-ansilume", "svc-ansilume", "OU=Service Accounts",
                   display="Ansilume service account", mail=None, password=SVC_PASSWORD)
        samdb.setexpiry("(sAMAccountName=svc-ansilume)", 0, no_expiry_req=True)

        U = {}
        U["jdoe"] = user("jdoe", "John Doe", ans, "John", "Doe")
        U["aadmin"] = user("aadmin", "Anna Admin", ans, "Anna", "Admin")
        U["vviewer"] = user("vviewer", "Viktor Viewer", ans, "Viktor", "Viewer")
        U["jmueller"] = user("jmueller", "Jörg Müller", ans, "Jörg", "Müller",
                             upn="joerg.mueller@" + MAIL_DOMAIN, mail="joerg.mueller@" + MAIL_DOMAIN)
        U["mschmidt"] = user("mschmidt", "Max Schmidt", ans, "Max", "Schmidt",
                             upn="max.schmidt@" + MAIL_DOMAIN)
        U["jadoe"] = user("jadoe", "Doe, Jane", ans, "Jane", "Doe", display="Jane Doe")
        U["jsmith"] = user("jsmith", "John Smith", ans, "John", "Smith")
        U["jsmith2"] = user("jsmith2", "John Smith", fin, "John", "Smith")
        U["obrien"] = user("o'brien", "Seán O'Brien (IT)", ans, "Seán", "O'Brien")
        U["ddisabled"] = user("ddisabled", "Doris Disabled", ans, "Doris", "Disabled")
        U["pexpired"] = user("pexpired", "Paul Expired", ans, "Paul", "Expired", must_change=True)
        U["llocked"] = user("llocked", "Lars Locked", ans, "Lars", "Locked")
        U["aexpired"] = user("aexpired", "Arne Expired", ans, "Arne", "Expired")
        U["nomail"] = user("nomail", "Nina Nomail", ans, "Nina", "Nomail", mail=None)
        U["dup1"] = user("dup1", "Dana Dup", ans, "Dana", "Dup", mail="shared@" + MAIL_DOMAIN)
        U["dup2"] = user("dup2", "Dirk Dup", ans, "Dirk", "Dup", mail="shared@" + MAIL_DOMAIN)
        U["nops"] = user("nops", "Nils Ops", ans, "Nils", "Ops")
        U["multi"] = user("multi", "Mia Multi", ans, "Mia", "Multi")
        U["nogroup"] = user("nogroup", "Norbert Nogroup", ans, "Norbert", "Nogroup")
        U["pgroup"] = user("pgroup", "Paula Primary", ans, "Paula", "Primary")
        U["outsider"] = user("outsider", "Otto Outsider", "OU=External", "Otto", "Outsider")
        U["nested1"] = user("nested1", "Nora Nested", ans, "Nora", "Nested")
        U["flook"] = user("flook", "Fiona Lookalike", fin, "Fiona", "Lookalike")
        # Names that the database's collation takes for one (utf8mb4_unicode_ci).
        U["jurgen"] = user("jurgen", "Jurgen Plain", ans, "Jurgen", "Plain")
        U["juergen"] = user("j\u00fcrgen", "J\u00fcrgen Umlaut", ans, "J\u00fcrgen", "Umlaut",
                            mail="juergen@" + MAIL_DOMAIN)

        # Disabled (userAccountControl 514 = NORMAL_ACCOUNT | ACCOUNTDISABLE)
        set_attrs(U["ddisabled"], userAccountControl="514")
        # Account expired yesterday (accountExpires in the past)
        set_attrs(U["aexpired"], accountExpires=filetime(time.time() - 86400))

        G = {}
        G["admins"] = group("Ansilume Admins", grp)
        G["operators"] = group("Ansilume Operators", grp)
        G["viewers"] = group("Ansilume Viewers", grp)
        G["teamops"] = group("Team Ops", grp)
        G["sued"] = group("Betrieb, Süd", grp, sam="Betrieb Süd")
        G["bulk"] = group("Bulk Users", grp)
        # A look-alike of the admin group in another OU: a name key of
        # LDAP_ROLE_MAPPING matches it, a DN key does not.
        G["lookalike"] = group("Ansilume Admins", fin, sam="Ansilume Admins Finance")

        add_members(G["admins"], [U["aadmin"], U["multi"], U["outsider"]])
        add_members(G["operators"], [U["jdoe"], U["multi"], U["ddisabled"], U["pexpired"],
                                     U["llocked"], U["aexpired"], U["pgroup"], G["teamops"]])
        add_members(G["viewers"], [U["vviewer"], U["multi"], U["jmueller"], U["mschmidt"],
                                   U["jadoe"], U["jsmith"], U["jsmith2"], U["obrien"],
                                   U["nomail"], U["dup1"], U["dup2"]])
        add_members(G["teamops"], [U["nops"], U["nested1"]])
        add_members(G["lookalike"], [U["flook"]])
        add_members(G["sued"], [U["jmueller"], U["jadoe"]])

        # Primary group: AD lists it in neither member nor memberOf.
        set_attrs(U["pgroup"], primaryGroupID=str(rid_of(G["operators"])))
        samdb.transaction_commit()
    except Exception:
        samdb.transaction_cancel()
        raise
    print("named users and groups: %.1fs" % (time.time() - t0))

    # A computer account under LDAP_BASE_DN with a known password: it must
    # never sign in, whatever LDAP_USER_FILTER says.
    samdb.newcomputer("kiosk01", computerou=ans)
    samdb.setpassword("(sAMAccountName=kiosk01$)", PASSWORD)

    t1 = time.time()
    bulk_dns = []
    samdb.transaction_start()
    try:
        for i in range(1, args.bulk + 1):
            sam = "bulk%04d" % i
            samdb.newuser(sam, PASSWORD, userou="OU=Bulk,OU=Users,OU=Departments",
                          givenname="Bulk", surname="User %04d" % i, useusernameascn=True,
                          mailaddress="%s@%s" % (sam, MAIL_DOMAIN))
            bulk_dns.append("CN=%s,OU=Bulk,OU=Users,OU=Departments,%s" % (sam, DOMAIN_DN))
        for start in range(0, len(bulk_dns), 500):
            add_members(G["bulk"], bulk_dns[start:start + 500])
        if bulk_dns:
            add_members(G["viewers"], bulk_dns[:50])
        samdb.transaction_commit()
    except Exception:
        samdb.transaction_cancel()
        raise
    print("%d bulk users: %.1fs" % (args.bulk, time.time() - t1))


if __name__ == "__main__":
    sys.exit(main())
