#!/bin/bash
# Usage: aufbauen.sh <instanzordner>  (idempotent, gibt keine Zugangsdaten aus)
# Legt für TemplateSwitchTest einen Nicht-Admin mit nur dem Modul „Einstellungen“ an: Gruppe „ACLI Einstellungen“
# (modules = settings) und Benutzer acli-settings. Das Passwort entsteht zufällig in <instanzordner>/.acli-settings-user
# (Rechte 600) und geht nur über stdin an contao:user:create. Nach einem Snapshot-Restore fehlt der Benutzer wieder;
# der Test ruft dieses Skript dann selbst auf.
set -eo pipefail
d="${1:?usage: aufbauen.sh <instanzordner>}"
case "$(basename "$d")" in acli-c53|acli-c57|acli-c53b|acli-c57b|acli-c53c|acli-c57c) ;; *) echo "only acli-c53/acli-c57 (and the b/c instances)" >&2; exit 2 ;; esac
cd "$d"
if [ ! -f .acli-settings-user ]; then
  (umask 077; printf 'username=acli-settings\npassword=%s\n' "$(openssl rand -hex 24)" > .acli-settings-user)
fi
q() { ddev mysql -N -B -e "$1" 2>/dev/null; }
[ -n "$(q "SELECT id FROM tl_user WHERE username='acli-settings'")" ] && exit 0
g=$(q "SELECT id FROM tl_user_group WHERE name='ACLI Einstellungen'")
if [ -z "$g" ]; then
  q "INSERT INTO tl_user_group (tstamp, name, modules) VALUES (UNIX_TIMESTAMP(), 'ACLI Einstellungen', 'a:1:{i:0;s:8:\"settings\";}')"
  g=$(q "SELECT id FROM tl_user_group WHERE name='ACLI Einstellungen'")
fi
# Passwort über stdin (verdeckte Abfrage und Bestätigung), nicht als Argument: sonst stünde es in der Prozessliste.
pw() { sed -n 's/^password=//p' .acli-settings-user; }
# Danach die Fragen nach Admin-Rechten (0 = nein) und Gruppen (Kennung der Gruppe).
{ pw; pw; echo 0; echo "$g"; } | ddev exec contao-console contao:user:create --username=acli-settings --name="ACLI Einstellungen" --email=acli-settings@example.test --language=de >/dev/null 2>&1
[ -n "$(q "SELECT id FROM tl_user WHERE username='acli-settings' AND admin=0")" ] || { echo "user acli-settings missing" >&2; exit 1; }
