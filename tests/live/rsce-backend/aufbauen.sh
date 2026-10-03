#!/bin/bash
# Usage: aufbauen.sh 53|57  (gibt keine Zugangsdaten aus; danach Snapshot acli-c5x-rsce von Hand)
# Baut die RSCE-Referenzelemente über das echte Backend auf (be.py). Braucht .acli-rsce-user (Rechte 600) im Instanzordner.
set -eo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# Nur die beiden Testinstanzen; der Ausgangs-Snapshot ist fest.
case "${1:-}" in
  53) base=acli-c53-booking-daten ;;
  57) base=acli-c57-booking-daten-v2 ;;
  *) echo "usage: aufbauen.sh 53|57" >&2; exit 2 ;;
esac
i=$1; d=$HOME/ddev/agent-cli/acli-c$i; cd "$d"
ddev snapshot restore "$base" >/dev/null 2>&1
ddev exec contao-console contao:migrate --no-interaction >/dev/null 2>&1
ddev exec contao-console cache:clear --env=prod >/dev/null 2>&1
# Passwort über stdin (verdeckte Abfrage und Bestätigung), nicht als Argument: sonst stünde es in der Prozessliste.
pw() { sed -n 's/^password=//p' .acli-rsce-user; }
{ pw; pw; } | ddev exec contao-console contao:user:create --username=acli-rsce --name="ACLI RSCE" --email=acli-rsce@example.test --language=de --admin >/dev/null 2>&1
echo '{"title":"RSCE Test","alias":"rsce-test","type":"regular","hide":true,"published":true}' | ddev exec contao-console agent:record:create tl_page --after=50 --operator=claude >/dev/null 2>&1
art=$(ddev mysql -N -B -e "SELECT a.id FROM tl_page p JOIN tl_article a ON a.pid=p.id WHERE p.alias='rsce-test'" 2>/dev/null)
[ -n "$art" ] || { echo "article for rsce-test missing" >&2; exit 1; }
cd "$here"
# be.py endet bei fehlgeschlagener Anmeldung oder Speicherung mit Exit 1; set -e/pipefail bricht dann ab.
mid=$(echo "{\"do\":\"article\",\"table\":\"tl_content\",\"pid\":$art,\"type\":\"rsce_acli_media\",\"values\":{\"rsce_field_beschriftung\":\"Bild & „Unterschrift“ \\\"ä\\\"\"}}" | python3 be.py "$d" create | python3 -c 'import json,sys; print(json.load(sys.stdin)["id"])')
sed "s/id=14096/id=$mid/" media-edit.json | python3 be.py "$d" edit >/dev/null
for t in simple list nested depends; do sed "s/\"pid\":146/\"pid\":$art/; s/\"PID\"/$art/" $t.json | python3 be.py "$d" create >/dev/null; done
python3 be.py "$d" create < modul.json >/dev/null
cd "$d"
ddev exec contao-console contao:migrate --no-interaction >/dev/null 2>&1
echo "c$i art=$art media=$mid"
